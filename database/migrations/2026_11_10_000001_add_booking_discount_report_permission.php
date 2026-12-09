<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddBookingDiscountReportPermission extends Migration
{
    public function up()
    {
        $this->updatePermissions('companies', 'modules', true);
        $this->updatePermissions('roles', 'permissions', true);
    }

    public function down()
    {
        $this->updatePermissions('companies', 'modules', false);
        $this->updatePermissions('roles', 'permissions', false);
    }

    private function updatePermissions(string $table, string $column, bool $add): void
    {
        DB::table($table)->orderBy('id')->chunkById(100, function ($records) use ($table, $column, $add) {
            foreach ($records as $record) {
                $modules = json_decode($record->{$column} ?? '', true);
                if (!is_array($modules)) {
                    continue;
                }

                foreach ($modules as &$module) {
                    if (($module['name'] ?? null) !== 'reports' || !is_array($module['childs'] ?? null)) {
                        continue;
                    }

                    $children = &$module['childs'];
                    $existing = array_search('booking-discount-reports', array_column($children, 'name'), true);
                    if ($add && $existing === false) {
                        $closedTrip = null;
                        foreach ($children as $index => $child) {
                            if (($child['name'] ?? null) === 'close-trip') {
                                $closedTrip = $index;
                                break;
                            }
                        }
                        $allowed = $closedTrip !== null && !empty($children[$closedTrip]['allow']);
                        array_splice($children, $closedTrip === null ? count($children) : $closedTrip + 1, 0, [[
                            'name' => 'booking-discount-reports',
                            'allow' => $allowed,
                        ]]);
                    } elseif (!$add && $existing !== false) {
                        array_splice($children, $existing, 1);
                    }
                    unset($children);
                }
                unset($module);

                DB::table($table)->where('id', $record->id)->update([$column => json_encode($modules)]);
            }
        });
    }
}
