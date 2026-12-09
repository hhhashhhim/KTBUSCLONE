<?php

namespace App\Models\CallCenter;

use App\Models\User;
use App\Models\Terminal;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;

class CallLog extends Model
{
    protected $table = 'call_center_calls';
    protected $guarded = [];
    protected $appends = ['reference'];
    protected $casts = [
        'company_id' => 'integer', 'terminal_id' => 'integer', 'agent_id' => 'integer',
        'assigned_to' => 'integer', 'resolved_by' => 'integer', 'ticket_id' => 'integer',
        'customer_id' => 'integer', 'parent_call_id' => 'integer',
        'shift' => 'integer', 'seat_count' => 'integer', 'change_seat_count' => 'integer',
        'proposed_refund_amount' => 'decimal:2',
    ];

    public function getReferenceAttribute() { return 'CC-' . $this->id; }
    public function agent() { return $this->belongsTo(User::class, 'agent_id')->select(['id', 'name']); }
    public function assignee() { return $this->belongsTo(User::class, 'assigned_to')->select(['id', 'name']); }
    public function assignees() { return $this->belongsToMany(User::class, 'call_center_call_assignees', 'call_id', 'user_id')->select(['users.id', 'users.name']); }
    public function passenger() { return $this->belongsTo(Customer::class, 'customer_id')->select(['id', 'name']); }
    public function resolver() { return $this->belongsTo(User::class, 'resolved_by')->select(['id', 'name']); }
    public function terminal() { return $this->belongsTo(Terminal::class)->select(['id', 'name']); }
}
