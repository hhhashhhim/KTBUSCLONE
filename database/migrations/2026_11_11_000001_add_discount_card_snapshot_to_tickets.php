<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDiscountCardSnapshotToTickets extends Migration
{
    public function up()
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('discount_card_assign_id')->nullable();
            $table->unsignedBigInteger('discount_card_type_id')->nullable();
            $table->string('discount_card_category_name')->nullable();
            $table->decimal('discount_card_amount', 12, 2)->nullable();
            $table->index(['company_id', 'discount_card_type_id', 'booked_time'], 'tickets_discount_card_report_idx');
            $table->index(['company_id', 'type', 'booked_time'], 'tickets_discount_booked_time_idx');
        });
    }

    public function down()
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_discount_card_report_idx');
            $table->dropIndex('tickets_discount_booked_time_idx');
            $table->dropColumn(['discount_card_assign_id', 'discount_card_type_id', 'discount_card_category_name', 'discount_card_amount']);
        });
    }
}
