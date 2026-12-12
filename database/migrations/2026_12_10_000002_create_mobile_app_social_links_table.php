<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMobileAppSocialLinksTable extends Migration
{
    public function up()
    {
        Schema::create('mobile_app_social_links', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id');
            $table->string('channel', 20);
            $table->boolean('enabled')->default(false);
            $table->string('url', 2048)->nullable();
            $table->primary(['company_id', 'channel']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('mobile_app_social_links');
    }
}
