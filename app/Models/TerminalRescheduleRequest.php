<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TerminalRescheduleRequest extends Model
{
    protected $guarded = [];
    protected $casts = ['payload' => 'array', 'ticket_ids' => 'array', 'new_ticket_ids' => 'array', 'decided_at' => 'datetime'];
    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }
    public function terminal() { return $this->belongsTo(Terminal::class)->withTrashed(); }
}
