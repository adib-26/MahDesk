<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Workspace;
use App\Services\AuditLogger;
use App\Services\CustomerAccountLinker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContactController extends Controller
{
    public function __construct(
        private CustomerAccountLinker $linker,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request, Workspace $workspace): Response
    {
        Gate::authorize('viewAny', [Contact::class, $workspace]);

        $q = $request->query('q');
        $user = $request->user();
        $role = $workspace->roleOf($user);

        $contacts = $workspace->contacts()
            ->withCount('tickets')
            ->when(! $user->isSuperAdmin() && ! $role?->isOrganizationAdmin(), fn ($query) => $query->whereHas(
                'tickets',
                fn ($tickets) => $tickets->visibleTo($user, $workspace),
            ))
            ->whereContains(['name', 'email', 'company'], $q)
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('desk/contacts/index', [
            'contacts' => $contacts,
            'filters' => ['q' => $q],
        ]);
    }

    public function show(Workspace $workspace, Contact $contact): Response
    {
        abort_unless($contact->workspace_id === $workspace->id, 404);
        Gate::authorize('view', $contact);

        $tickets = $contact->tickets()
            ->visibleTo(request()->user(), $workspace)
            ->with(['assignee:id,name', 'tags:id,name,color'])
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('desk/contacts/show', [
            'contact' => $contact,
            'tickets' => $tickets,
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('create', [Contact::class, $workspace]);

        $validated = $this->validated($request, $workspace);

        $contact = $workspace->contacts()->create($validated);
        $this->linker->link($workspace, $contact);

        return back()->with('success', 'Contact created.');
    }

    public function update(Request $request, Workspace $workspace, Contact $contact): RedirectResponse
    {
        abort_unless($contact->workspace_id === $workspace->id, 404);
        Gate::authorize('update', $contact);

        $validated = $this->validated($request, $workspace, $contact);
        $emailChanged = strcasecmp($validated['email'], $contact->email) !== 0;

        $contact->update($validated);
        $this->linker->sync($workspace, $contact->fresh(), $emailChanged);

        return back()->with('success', 'Contact updated.');
    }

    public function destroy(Request $request, Workspace $workspace, Contact $contact): RedirectResponse
    {
        abort_unless($contact->workspace_id === $workspace->id, 404);
        Gate::authorize('delete', $contact);

        $ticketCount = $contact->tickets()->count();
        $this->audit->record('contact.deleted', $request->user(), $workspace, $contact, [
            'email' => $contact->email,
            'ticket_count' => $ticketCount,
        ]);
        $contact->delete();

        return redirect()
            ->route('desk.contacts.index', $workspace)
            ->with('success', $ticketCount > 0 ? 'Contact deleted along with their tickets.' : 'Contact deleted.');
    }

    private function validated(Request $request, Workspace $workspace, ?Contact $contact = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => [
                'required', 'email', 'max:150',
                Rule::unique('contacts', 'email')
                    ->where('workspace_id', $workspace->id)
                    ->ignore($contact?->id),
            ],
            'phone' => ['nullable', 'string', 'max:50'],
            'company' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
