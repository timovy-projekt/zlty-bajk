<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     *
     * Reset tokens are keyed by email, so an address change invalidates tokens
     * for both the previous address and any previous owner of the new address.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);

            if ($user->email !== $request->validated('email')) {
                Password::deleteToken($user);
                $user->fill($request->validated());
                Password::deleteToken($user);
                $user->email_verified_at = null;
            } else {
                $user->fill($request->validated());
            }

            $user->save();

            return $user;
        }, 3);

        $authenticatedUser = $request->user();
        $authenticatedUser->fill($user->only(['first_name', 'last_name', 'email']));
        $authenticatedUser->email_verified_at = $user->email_verified_at;
        $authenticatedUser->syncOriginalAttributes(['first_name', 'last_name', 'email', 'email_verified_at']);

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Deactivate the user's account and end the current session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        $user->is_active = false;
        $user->save();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
