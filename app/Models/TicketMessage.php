<?php

namespace App\Models;

use App\Observers\TicketMessageObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ObservedBy(TicketMessageObserver::class)]
class TicketMessage extends Model
{
    use HasFactory;

    protected $fillable = ['ticket_id', 'author_id', 'kind', 'is_from_contact', 'body', 'meta', 'message_id'];

    /** A new reply should move the ticket up a queue sorted by recency. */
    protected $touches = ['ticket'];

    protected function casts(): array
    {
        return [
            'is_from_contact' => 'boolean',
            'meta' => 'array',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class)->orderBy('id');
    }
}
