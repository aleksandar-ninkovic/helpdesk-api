<?php

/*
|--------------------------------------------------------------------------
| Application strings
|--------------------------------------------------------------------------
|
| Text this application writes, as opposed to Laravel's own (auth, validation
| and pagination already have their own files here).
|
| There is one locale and no way to choose another yet. Extraction is what
| gets expensive as the product grows; translation can wait until someone
| asks for a second language.
|
| Worth knowing when that day comes: this application has three audiences with
| potentially different languages, not one. Agents read the console and their
| notifications. A tenant's customers read invitations, and eventually the
| portal and the widget — a different language from the agents answering them,
| quite possibly. And a tenant needs a default for both. Whichever of those a
| string belongs to decides where its locale comes from, so the grouping below
| is by audience rather than by feature.
|
*/

return [

    // Sent to a tenant's own people.
    'agent' => [
        'new_message' => [
            'subject_note_prefix' => '[Note] ',
            'greeting' => 'Hello',
            'note_line' => ':name left an internal note:',
            'reply_line' => ':name added a message:',
            'action' => 'Open conversation',
        ],
        'snooze_ended' => [
            'subject_prefix' => '[Reminder] ',
            'line' => 'This conversation was snoozed until now and is back in the queue.',
            'action' => 'Open conversation',
        ],
    ],

    // Sent to someone who does not have an account yet, so it has to stand on
    // its own with no context around it.
    'invitation' => [
        'subject' => "You've been invited to :tenant",
        'greeting' => 'Hello',
        'line' => "You've been invited to join :tenant as a :role.",
        'action' => 'Accept invitation',
        'expiry' => 'This invitation expires in :days days.',
        'unexpected' => "If you weren't expecting this, you can ignore it.",
    ],

    // Seen by a contact, on mail an agent sends them.
    'mail' => [
        'default_subject' => 'Your conversation',
    ],

    'validation' => [
        'slug' => 'The slug may only contain lowercase letters, numbers and hyphens.',
        'shortcode' => 'The shortcode may only contain lowercase letters, numbers and hyphens.',
    ],

];
