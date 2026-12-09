<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class CreateTerminalRescheduleRequests extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('terminals', 'reschedule_allowed')) {
            Schema::table('terminals', function (Blueprint $table) { $table->boolean('reschedule_allowed')->default(false); });
        }
        if (!Schema::hasTable('terminal_reschedule_requests')) {
            Schema::create('terminal_reschedule_requests', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('company_id');
                $table->string('reference', 50)->unique();
                $table->unsignedBigInteger('terminal_id');
                $table->unsignedBigInteger('requested_by');
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->string('status', 20)->default('pending');
                $table->json('ticket_ids');
                $table->json('new_ticket_ids')->nullable();
                $table->json('payload');
                $table->text('decision_reason')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'status']);
            });
        }
        foreach (['companies' => 'modules', 'roles' => 'permissions'] as $table => $column) {
            DB::table($table)->orderBy('id')->each(function ($row) use ($table, $column) {
                $modules = json_decode($row->$column, true);
                if (!is_array($modules)) return;
                $allow = $table === 'companies' || \App\Support\CallCenterPermissions::isAdminRole($row->name ?? '');
                foreach ($modules as &$menu) {
                    if (($menu['name'] ?? '') !== 'ticketing') continue;
                    if (collect($menu['childs'] ?? [])->contains('name', 'terminal-reschedule')) continue;
                    $menu['childs'][] = ['name' => 'terminal-reschedule', 'allow' => $allow, 'buttons' => [
                        ['name' => 'view-reschedule-request', 'allow' => $allow],
                        ['name' => 'approve-reschedule-request', 'allow' => $allow],
                        ['name' => 'reject-reschedule-request', 'allow' => $allow],
                    ]];
                }
                unset($menu);
                DB::table($table)->where('id', $row->id)->update([$column => json_encode($modules)]);
            });
        }
    }

    public function down()
    {
        // Financial audit history must never disappear on a deployment rollback.
        throw new RuntimeException('Disable TERMINAL_RESCHEDULE_APPROVAL_ENABLED instead; reschedule history is retained.');
    }
}
