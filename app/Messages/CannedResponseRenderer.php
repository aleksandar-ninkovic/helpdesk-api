<?php

namespace App\Messages;

use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Fills the placeholders in a canned response.
 *
 * Substitution against a fixed whitelist, never a template engine. These
 * templates are written by tenant users, and handing user-supplied strings to
 * anything that compiles turns "someone typed a message" into "someone ran
 * code on our server". Plain replacement of known tokens is dull and cannot do
 * that.
 *
 * Every token has a fallback, because the interesting cases are the missing
 * ones. A contact who wrote in from an address with no display name is
 * completely ordinary; rendering "Hi ," or "Hi {{contact.name}}," into a
 * customer's inbox is not.
 */
class CannedResponseRenderer
{
    /**
     * The tokens a response may use, in the order they are offered.
     *
     * Advertised to the editor from here rather than restated in the browser:
     * a token offered but not substituted renders as nothing, which looks like
     * a bug in the reply rather than a mismatch between two lists. A test
     * asserts this is exactly the set values() fills.
     *
     * There is no agent phone token, and this is not an oversight. `users.phone`
     * is there so colleagues can reach each other; these templates are rendered
     * into mail a customer reads, so a token here would put someone's private
     * number in front of strangers. A test asserts its absence. The tenant's
     * own support number is a different thing entirely — organisational rather
     * than personal — and is published deliberately.
     */
    public const TOKENS = [
        'contact.first_name',
        'contact.name',
        'contact.email',
        'agent.first_name',
        'agent.name',
        'conversation.subject',
        'inbox.name',
    ];

    public function render(CannedResponse $response, Conversation $conversation, User $agent): string
    {
        $body = $response->body;

        foreach ($this->values($conversation, $agent) as $token => $value) {
            $body = str_replace('{{'.$token.'}}', $value, $body);
        }

        // Anything left is a token nobody defined — a typo, or one removed
        // since the response was written. Stripped rather than sent: the agent
        // sees the gap in the preview, and a customer never sees the braces.
        return (string) preg_replace('/\{\{\s*[\w.]+\s*\}\}/', '', $body);
    }

    /**
     * The tokens a response may use. Adding one here is the only way to make
     * it available, which is the point.
     *
     * @return array<string, string>
     */
    private function values(Conversation $conversation, User $agent): array
    {
        $contact = $conversation->contact;

        return [
            'contact.name' => $this->contactName($contact),
            'contact.first_name' => Str::before($this->contactName($contact), ' '),
            'contact.email' => (string) $contact?->email,
            'agent.name' => $agent->name,
            'agent.first_name' => Str::before($agent->name, ' '),
            'conversation.subject' => (string) $conversation->subject,
            'inbox.name' => (string) $conversation->inbox?->name,
        ];
    }

    /**
     * A name to greet someone by.
     *
     * Falls back to the local part of the address before giving up on
     * "there" — "Hi ana" is worse than "Hi Ana Petrovic" and much better than
     * "Hi there" for someone who has written in three times.
     */
    private function contactName(?Contact $contact): string
    {
        if ($contact === null) {
            return 'there';
        }

        if (filled($contact->name)) {
            return $contact->name;
        }

        $local = Str::before((string) $contact->email, '@');

        return $local === '' ? 'there' : $local;
    }
}
