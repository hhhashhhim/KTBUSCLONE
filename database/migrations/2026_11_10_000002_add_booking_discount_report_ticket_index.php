<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddBookingDiscountReportTicketIndex extends Migration
{
    public function up()
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->index(['company_id', 'type', 'created_at'], 'tickets_discount_report_lookup');
        });
    }

    public function down()
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_discount_report_lookup');
        });
    }
}
