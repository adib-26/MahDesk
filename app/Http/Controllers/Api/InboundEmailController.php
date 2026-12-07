<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InboundEmail\InboundEmailIngestor;
use App\Services\InboundEmail\PostmarkInboundParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class InboundEmailController extends Controller
{
    /**
     * Postmark inbound webhook. Configure the webhook URL with HTTP basic auth,
     * e.g. https://inbound:SECRET@desk.example.com/api/v1/inbound/email/postmark,
     * or send the secret in an X-Inbound-Secret header.
     */
    public function postmark(Request $request, InboundEmailIngestor $ingestor, PostmarkInboundParser $parser): JsonResponse
    {
        $secret = (string) config('services.inbound_email.secret');
        $provided = (string) ($request->header('X-Inbound-Secret') ?? $request->getPassword() ?? '');

        // Fail closed: without a configured secret the endpoint accepts nothing.
        // 403 also tells Postmark not to retry.
        abort_if($secret === '' || ! hash_equals($secret, $provided), 403);

        $maxBytes = (int) config('services.inbound_email.max_payload_bytes');
        $declared = $request->header('Content-Length');
        if ((is_numeric($declared) && (int) $declared > $maxBytes) || strlen($request->getContent()) > $maxBytes) {
            return response()->json(['message' => 'Inbound email payload is too large.'], 413);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || array_is_list($payload)) {
            return response()->json(['message' => 'Inbound email payload must be a JSON object.'], 422);
        }

        if ($this->recipientCount($payload) > (int) config('services.inbound_email.max_recipients')) {
            return response()->json(['message' => 'Inbound email has too many recipients.'], 422);
        }

        try {
            $record = $ingestor->ingest($parser, $payload);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['id' => $record->id, 'status' => $record->status]);
    }

    /**
     * Postmark sends To/Cc/Bcc as comma-separated strings and the structured
     * lists as ToFull/CcFull/BccFull. Count addresses, not the raw strings.
     */
    private function recipientCount(array $payload): int
    {
        $emails = [];

        foreach (['ToFull', 'CcFull', 'BccFull'] as $field) {
            foreach ((array) ($payload[$field] ?? []) as $recipient) {
                if (is_array($recipient) && ! empty($recipient['Email'])) {
                    $emails[] = strtolower(trim((string) $recipient['Email']));
                }
            }
        }

        if ($emails === []) {
            foreach (['To', 'Cc', 'Bcc', 'OriginalRecipient'] as $field) {
                $value = $payload[$field] ?? '';
                if (! is_string($value) || $value === '') {
                    continue;
                }

                preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $matches);
                foreach ($matches[0] as $email) {
                    $emails[] = strtolower($email);
                }
            }
        }

        return count(array_unique($emails));
    }
}
