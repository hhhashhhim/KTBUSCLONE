<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMobileAppReleasePoliciesTable extends Migration
{
    public function up()
    {
        Schema::create('mobile_app_release_policies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('platform', 7);
            $table->string('latest_version', 30);
            $table->string('minimum_supported_version', 30);
            $table->boolean('force_update');
            $table->string('store_url')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'platform']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('mobile_app_release_policies');
    }
}
