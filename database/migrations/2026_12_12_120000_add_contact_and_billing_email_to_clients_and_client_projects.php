<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('contact_name', 255)->nullable()->after('name');
            $table->string('billing_email', 255)->nullable()->after('email_secondary');
        });

        Schema::table('client_projects', function (Blueprint $table) {
            $table->string('client_contact_name', 255)->nullable()->after('client_name');
            $table->string('client_billing_email', 255)->nullable()->after('client_email_secondary');
        });
    }

    public function down(): void
    {
        Schema::table('client_projects', function (Blueprint $table) {
            $table->dropColumn(['client_contact_name', 'client_billing_email']);
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['contact_name', 'billing_email']);
        });
    }
};
