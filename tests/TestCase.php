<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function createBikeTypesTable(): void
    {
        if (config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Bicycle type tests require in-memory SQLite.');
        }

        Schema::create('bike_types', function (Blueprint $table): void {
            $table->smallIncrements('id');
            $table->string('code', 30)->unique();
            $table->string('name', 100);
        });

        DB::table('bike_types')->insert([
            ['code' => 'standard', 'name' => 'Standard'],
            ['code' => 'junior', 'name' => 'Junior'],
            ['code' => 'senior', 'name' => 'Senior'],
        ]);
    }

    protected function createRentalApplicationsTable(): void
    {
        if (config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Rental application tests require in-memory SQLite.');
        }

        Schema::create('rental_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('bike_type', 30)->nullable();
            $table->string('status', 20)->default('submitted');
            $table->dateTime('submitted_at')->useCurrent();
            $table->dateTime('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent();
            $table->unique(['id', 'user_id'], 'uq_applications_id_user');
            $table->index(['user_id', 'status'], 'ix_applications_user_status');
            $table->index(['status', 'submitted_at'], 'ix_applications_status_submitted');
        });
    }

    protected function createRentalDetailsTables(): void
    {
        if (config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Rental detail tests require in-memory SQLite.');
        }

        Schema::create('bikes', function (Blueprint $table): void {
            $table->id();
            $table->string('inventory_number', 50)->unique();
            $table->string('serial_number', 100)->nullable()->unique();
            $table->string('model', 150)->nullable();
            $table->string('bike_type', 30)->nullable();
            $table->string('status', 20)->default('ready');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('rentals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreign(['application_id', 'user_id'])->references(['id', 'user_id'])->on('rental_applications');
            $table->foreignId('bike_id')->constrained('bikes');
            $table->string('status', 20)->default('reserved');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('handed_over_at')->nullable();
            $table->dateTime('returned_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_id')->constrained('rentals');
            $table->string('type', 30);
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3)->default('EUR');
            $table->date('due_date');
            $table->string('payment_reference', 10)->unique();
            $table->string('status', 20)->default('issued');
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_request_id')->constrained('payment_requests');
            $table->decimal('amount', 10, 2);
            $table->dateTime('paid_at');
            $table->string('method', 20)->default('bank_transfer');
            $table->string('bank_reference')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }
}
