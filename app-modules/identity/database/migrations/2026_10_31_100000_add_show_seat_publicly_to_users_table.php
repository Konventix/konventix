<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `show_seat_publicly` (ADR-0089 §1): the person's opt-in to be named — by
 * their handle — on the public seat plan of an event whose organizer allows
 * names there. A choice of its own beside `listed_in_attendees` (ADR-0064):
 * a seat says *where* somebody will be, which an attendee list does not.
 * Defaults every existing row to false — disclosure is by choice, so nobody
 * is named for a feature that did not exist when they bought a ticket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('show_seat_publicly')->default(false)->after('listed_in_attendees');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('show_seat_publicly');
        });
    }
};
