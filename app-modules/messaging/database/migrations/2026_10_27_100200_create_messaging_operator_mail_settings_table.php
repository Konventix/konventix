<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #562 D9: the console's overrides of the operator's bounce mailbox, one
     * row per instance in the shape of `console_oidc_settings` (ADR-0083):
     * every column nullable, null = the environment decides. The password is
     * `text` because it is stored encrypted.
     */
    public function up(): void
    {
        Schema::create('messaging_operator_mail_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('bounce_address')->nullable();
            $table->boolean('bounce_verp')->nullable();
            $table->string('bounce_imap_host')->nullable();
            $table->unsignedInteger('bounce_imap_port')->nullable();
            $table->string('bounce_imap_encryption', 16)->nullable();
            $table->string('bounce_imap_username')->nullable();
            $table->text('bounce_imap_password')->nullable();
            $table->string('bounce_imap_folder')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_operator_mail_settings');
    }
};
