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
        'agent.last_name',
        'agent.name',
        'conversation.subject',
        'inbox.name',
        // The tenant's own published details. These exist so a signature can
        // say how to reach the company without the number being retyped into
        // every template — and being organisational rather than personal is
        // exactly what makes publishing them safe.
        'tenant.name',
        'tenant.support_email',
        'tenant.support_phone',
        'tenant.website',
        'tenant.address',
    ];

    /**
     * Fills a saved reply's placeholders for one conversation and agent.
     *
     * @return string the body with every known token substituted, and any
     *                unknown one stripped rather than left showing braces
     */
    public function render(CannedResponse $response, Conversation $conversation, User $agent): string
    {
        return $this->renderTemplate($response->body, $conversation, $agent);
    }

    /**
     * The same substitution against any template string.
     *
     * Signatures are stored on the inbox rather than as a CannedResponse, and
     * both draw on the same tokens — a second implementation would be a second
     * list to keep in step, which is exactly what the served placeholder list
     * exists to avoid.
     */
    public function renderTemplate(string $body, Conversation $conversation, User $agent): string
    {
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

        // From the conversation rather than TenantContext: this renderer also
        // runs inside a queued listener, and reading the tenant off the record
        // being rendered cannot disagree with it the way ambient state can.
        $tenant = $conversation->tenant;

        return [
            'contact.name' => $this->contactName($contact),
            'contact.first_name' => Str::before($this->contactName($contact), ' '),
            'contact.email' => (string) $contact?->email,
            'agent.name' => $agent->name,
            // Through the model, so a filled-in column wins over splitting the
            // display name and someone who goes by Alex is not called
            // Aleksandar in every reply.
            'agent.first_name' => $agent->firstName(),
            'agent.last_name' => $agent->lastName(),
            'conversation.subject' => (string) $conversation->subject,
            'inbox.name' => (string) $conversation->inbox?->name,
            // The public name, not the workspace name: what a customer should
            // see is a question already answered on the model.
            'tenant.name' => (string) $tenant?->publicName(),
            'tenant.support_email' => (string) $tenant?->support_email,
            'tenant.support_phone' => (string) $tenant?->support_phone,
            'tenant.website' => (string) $tenant?->website_url,
            'tenant.address' => (string) $tenant?->address,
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
