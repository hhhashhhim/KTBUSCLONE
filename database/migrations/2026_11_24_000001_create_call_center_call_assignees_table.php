<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCallCenterCallAssigneesTable extends Migration
{
    public function up()
    {
        Schema::create('call_center_call_assignees', function (Blueprint $table) {
            $table->unsignedBigInteger('call_id');
            $table->unsignedBigInteger('user_id');
            $table->primary(['call_id', 'user_id']);
            $table->index(['user_id', 'call_id'], 'cc_assignees_user_call');
        });
    }

    public function down()
    {
        Schema::dropIfExists('call_center_call_assignees');
    }
}
