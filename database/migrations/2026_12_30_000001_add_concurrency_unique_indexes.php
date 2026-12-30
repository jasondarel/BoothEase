<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unique('booking_id', 'payments_booking_id_unique');
            $table->unique('transaction_id', 'payments_transaction_id_unique');
        });

        Schema::table('ratings', function (Blueprint $table) {
            $table->unique(['event_id', 'rater_id', 'ratee_id'], 'ratings_event_rater_ratee_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_booking_id_unique');
            $table->dropUnique('payments_transaction_id_unique');
        });

        Schema::table('ratings', function (Blueprint $table) {
            $table->dropUnique('ratings_event_rater_ratee_unique');
        });
    }
};
