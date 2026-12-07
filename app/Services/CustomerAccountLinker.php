<?php

namespace App\Services;

use App\Enums\MemberRole;
use App\Models\Contact;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Str;

class CustomerAccountLinker
{
    /**
     * Link a contact to a verified user with the same email and make that user
     * a customer member, so they see the ticket in the customer portal.
     * Unverified accounts are ignored. Claiming a mailbox before the owner
     * proves they can read it must not grant their tickets.
     */
    public function link(Workspace $workspace, Contact $contact): void
    {
        if ($contact->user_id) {
            return;
        }

        $user = $this->verifiedUser($contact->email);

        if (! $user) {
            return;
        }

        $this->attach($workspace, $contact, $user);
    }

    /**
     * After the user proves they own the address, claim every unlinked contact
     * that uses it.
     */
    public function linkVerifiedUser(User $user): void
    {
        if (! $user->hasVerifiedEmail()) {
            return;
        }

        Contact::query()
            ->whereNull('user_id')
            ->whereRaw('lower(email) = ?', [Str::lower($user->email)])
            ->with('workspace')
            ->get()
            ->each(fn (Contact $contact) => $this->attach($contact->workspace, $contact, $user));
    }

    /**
     * Drop links that belonged to the previous address. Customer membership
     * goes with them when no contact in that workspace still points at the user.
     * Staff roles are left alone.
     */
    public function unlinkPreviousEmail(User $user, string $previousEmail): void
    {
        Contact::query()
            ->where('user_id', $user->id)
            ->whereRaw('lower(email) = ?', [Str::lower($previousEmail)])
            ->with('workspace')
            ->get()
            ->each(function (Contact $contact) use ($user) {
                $contact->forceFill(['user_id' => null])->save();
                $this->detachCustomerIfOrphaned($contact->workspace, $user->id);
            });
    }

    /**
     * Re-evaluate the account link after a contact email change. A contact that
     * already has tickets is not handed to a different account.
     */
    public function sync(Workspace $workspace, Contact $contact, bool $emailChanged): void
    {
        if ($emailChanged && $contact->user_id) {
            $previous = (int) $contact->user_id;
            $contact->forceFill(['user_id' => null])->save();
            $this->detachCustomerIfOrphaned($workspace, $previous);
        }

        if ($contact->user_id) {
            return;
        }

        if ($emailChanged && $contact->tickets()->exists()) {
            return;
        }

        $this->link($workspace, $contact);
    }

    private function verifiedUser(string $email): ?User
    {
        return User::query()
            ->where('email', Str::lower($email))
            ->whereNotNull('email_verified_at')
            ->first();
    }

    private function attach(Workspace $workspace, Contact $contact, User $user): void
    {
        if (! $contact->user_id) {
            $contact->forceFill(['user_id' => $user->id])->save();
        }

        if (! $workspace->hasMember($user)) {
            $workspace->members()->attach($user->id, ['role' => MemberRole::Customer->value]);
        }
    }

    private function detachCustomerIfOrphaned(Workspace $workspace, int $userId): void
    {
        if ($workspace->contacts()->where('user_id', $userId)->exists()) {
            return;
        }

        $user = User::query()->find($userId);

        if ($user && $workspace->roleOf($user) === MemberRole::Customer) {
            $workspace->members()->detach($userId);
        }
    }
}
