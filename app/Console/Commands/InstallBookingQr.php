<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\Account\AccountHead;
use App\Models\Account\AccountGroup;
use App\Models\Account\Account;

class InstallBookingQr extends Command
{
    protected $signature = 'qr:install {--company=1} {--user= : Existing user ID in this company}';
    protected $description = 'Create the company-wide Bank Alfalah QR bank account head (idempotent; no credentials changed)';

    public function handle()
    {
        $company = (int) $this->option('company');
        $user = \App\Models\User::where('company_id', $company)->whereKey($this->option('user'))->first();
        if (!$user) { $this->error('Supply --user with an existing user ID belonging to this company.'); return 1; }
        $id = DB::transaction(function () use ($company, $user) {
            \App\Models\Company::whereKey($company)->lockForUpdate()->firstOrFail();
            $existing = DB::table('booking_qr_accounts')->where('company_id', $company)->first();
            if ($existing) { return $existing->account_head_id; }
            $group = AccountGroup::where('company_id', $company)->where('name', 'BANK - CURRENT ACCOUNTS')->firstOrFail();
            $account = Account::where('company_id', $company)->whereKey($group->account_id)->firstOrFail();
            $head = AccountHead::firstOrCreate(['company_id' => $company, 'name' => 'BANK ALFALAH QR CLEARING', 'group_id' => $group->id], [
                'code' => str_pad((int) AccountHead::where('company_id', $company)->where('group_id', $group->id)->max('code') + 1, 4, '0', STR_PAD_LEFT),
                'parent_account_id' => $account->parent_id, 'account_id' => $account->id, 'parent_group_id' => $group->parent_id, 'added_by' => $user->id,
            ]);
            // This is a clearing ledger, not an invented physical bank account/IBAN.
            DB::table('banks')->insert(['name' => 'Bank Alfalah QR Clearing', 'address' => '', 'iban' => '', 'account_number' => '',
                'balance' => 0, 'status' => 'active', 'account_head_id' => $head->id, 'company_id' => $company,
                'added_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('booking_qr_accounts')->insert(['company_id' => $company, 'account_head_id' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
            return $head->id;
        });
        $this->info('QR bank account head ready: '.$id.'. Credentials and enablement are configured separately.');
        return 0;
    }
}
