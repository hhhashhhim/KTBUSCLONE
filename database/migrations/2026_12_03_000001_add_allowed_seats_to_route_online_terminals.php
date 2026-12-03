<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAllowedSeatsToRouteOnlineTerminals extends Migration
{
    public function up()
    {
        Schema::table('route_online_terminals', function (Blueprint $table) {
            // NULL inherits the existing route-wide list; empty string explicitly allows all.
            $table->text('allowed_seats')->nullable();
        });
    }

    public function down()
    {
        Schema::table('route_online_terminals', function (Blueprint $table) {
            $table->dropColumn('allowed_seats');
        });
    }
}
