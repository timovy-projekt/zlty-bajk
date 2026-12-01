<?php

namespace App\Http\Controllers;

use App\Models\PaymentRequest;
use App\Models\Rental;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class DocumentController extends Controller
{
    public function rentalContractIndex(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', Rental::class);

        return redirect()->route(
            $request->user()->isAdmin() ? 'admin.dashboard' : 'dashboard',
            $request->user()->isAdmin() ? [] : ['tab' => 'applications'],
        )->with('document-status', 'Zmluvu vyberte pri konkrétnom prenájme v prehľade žiadostí.');
    }

    public function rentalContract(Rental $rental): Response
    {
        Gate::authorize('view', $rental);

        $rental->load([
            'user:id,first_name,last_name,email,phone,street_address,postal_code,city,date_of_birth,id_number',
            'bike:id,inventory_number,model',
            'paymentRequests',
        ]);

        $pdf = Pdf::loadView('documents.rental-contract', [
            'rental' => $rental,
            'user' => $rental->user,
            'rentalFeeAmount' => $this->contractAmount($rental, 'rental_fee'),
            'depositAmount' => $this->contractAmount($rental, 'deposit'),
            'rentalStatus' => match ($rental->status) {
                'reserved' => 'Rezervovaný',
                'active' => 'Aktívny',
                'overdue' => 'Po termíne vrátenia',
                'closed' => 'Ukončený',
                'cancelled' => 'Zrušený',
                default => $rental->status,
            },
        ]);

        return $pdf->stream('najomna-zmluva-'.$rental->id.'.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    private function contractAmount(Rental $rental, string $type): ?string
    {
        $requests = $rental->paymentRequests->where('type', $type)->where('status', 'issued');

        if ($requests->isEmpty()) {
            return null;
        }

        abort_if($requests->contains(fn (PaymentRequest $payment): bool => $payment->currency !== 'EUR'), 409, 'Platobné predpisy prenájmu majú nepodporovanú menu.');

        return (string) $requests->reduce(
            fn (BigDecimal $total, PaymentRequest $payment): BigDecimal => $total->plus($payment->amount),
            BigDecimal::of('0.00'),
        );
    }

    public function vop(): Response
    {
        return Pdf::loadView('documents.vop')->stream('vop.pdf');
    }

    public function gdpr(): Response
    {
        return Pdf::loadView('documents.gdpr')->stream('gdpr.pdf');
    }
}
