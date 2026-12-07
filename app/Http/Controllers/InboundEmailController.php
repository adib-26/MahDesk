<?php

namespace App\Http\Controllers;

use App\Authorization\RolePermissions;
use App\Enums\Permission;
use App\Models\InboundEmail;
use App\Models\Ticket;
use App\Models\Workspace;
use App\Services\InboundEmail\EmailText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InboundEmailController extends Controller
{
    public function index(Request $request, Workspace $workspace): Response
    {
        Gate::authorize('viewAny', [Ticket::class, $workspace]);

        $user = $request->user();
        $canSeeUnlinked = $user->isSuperAdmin()
            || RolePermissions::allows($workspace->roleOf($user), Permission::ViewAllTickets);
        $visibleTicketIds = Ticket::query()->visibleTo($user, $workspace)->select('tickets.id');

        $emails = InboundEmail::query()
            ->where('workspace_id', $workspace->id)
            ->where(function ($query) use ($visibleTicketIds, $canSeeUnlinked) {
                $query->whereIn('ticket_id', $visibleTicketIds);
                if ($canSeeUnlinked) {
                    $query->orWhereNull('ticket_id');
                }
            })
            ->with('ticket:id,number')
            ->latest()
            ->paginate(25)
            ->through(function (InboundEmail $email): array {
                $payload = $email->payload ?? [];

                return [
                    'id' => $email->id,
                    'from' => $email->from_email,
                    'subject' => $email->subject ?: '(No subject)',
                    'body' => $this->readableBody($payload),
                    'status' => $email->status,
                    'status_reason' => $email->status_reason,
                    'provider' => $email->provider,
                    'created_at' => $email->created_at?->toISOString(),
                    'ticket' => $email->ticket ? ['id' => $email->ticket->id, 'number' => $email->ticket->number] : null,
                ];
            });

        return Inertia::render('desk/emails/index', [
            'emails' => $emails,
            'inboundAddress' => $workspace->inboundEmailAddress(),
        ]);
    }

    /** Plain text only. Raw HTML from the provider is not sent to the browser. */
    private function readableBody(array $payload): string
    {
        $text = trim((string) ($payload['text'] ?? $payload['TextBody'] ?? ''));

        if ($text !== '') {
            return $text;
        }

        $html = (string) ($payload['html'] ?? $payload['HtmlBody'] ?? '');

        return $html === '' ? '' : EmailText::fromHtml($html);
    }
}
