<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexCustomersRequest;
use App\Http\Requests\Api\V1\SaveCustomerRequest;
use App\Http\Resources\V1\CustomerResource;
use App\Models\Contact;
use App\Models\Workspace;
use App\Services\AuditLogger;
use App\Services\CustomerAccountLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    public function __construct(
        private CustomerAccountLinker $linker,
        private AuditLogger $audit,
    ) {}

    public function index(IndexCustomersRequest $request, Workspace $organization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Contact::class, $organization]);

        $user = $request->user();
        $role = $organization->roleOf($user);

        $query = $organization->contacts()
            ->withCount('tickets')
            // Outside org admins, people only see customers whose tickets they can see.
            ->when(! $user->isSuperAdmin() && ! $role?->isOrganizationAdmin(), fn ($q) => $q->whereHas(
                'tickets',
                fn ($tickets) => $tickets->visibleTo($user, $organization),
            ))
            ->whereContains(['name', 'email', 'company'], $request->filter('q'))
            ->when($request->filter('company'), fn ($q, $company) => $q->where('company', $company))
            ->when($request->has('has_account'), fn ($q) => $request->boolean('has_account')
                ? $q->whereNotNull('user_id')
                : $q->whereNull('user_id'));

        return CustomerResource::collection(
            $request->applySort($query)->paginate($request->perPage())->withQueryString(),
        );
    }

    public function store(SaveCustomerRequest $request, Workspace $organization): JsonResponse
    {
        $contact = $organization->contacts()->create($request->validated());
        $this->linker->link($organization, $contact);

        return CustomerResource::make($contact->loadCount('tickets'))->response()->setStatusCode(201);
    }

    public function show(Workspace $organization, Contact $contact): CustomerResource
    {
        Gate::authorize('view', $contact);

        return CustomerResource::make($contact->loadCount('tickets'));
    }

    public function update(SaveCustomerRequest $request, Workspace $organization, Contact $contact): CustomerResource
    {
        $validated = $request->validated();
        $emailChanged = array_key_exists('email', $validated)
            && strcasecmp($validated['email'], $contact->email) !== 0;

        $contact->update($validated);
        $this->linker->sync($organization, $contact->fresh(), $emailChanged);

        return CustomerResource::make($contact->loadCount('tickets'));
    }

    /** Deleting a customer also deletes their tickets. */
    public function destroy(Request $request, Workspace $organization, Contact $contact): JsonResponse
    {
        Gate::authorize('delete', $contact);

        $this->audit->record('contact.deleted', $request->user(), $organization, $contact, [
            'email' => $contact->email,
            'ticket_count' => $contact->tickets()->count(),
        ]);
        $contact->delete();

        return response()->json(null, 204);
    }
}
