<?php

namespace App\Enums;

/**
 * How a conversation reaches the tenant.
 *
 * Only Email is implemented; the others exist so the schema doesn't have to
 * be migrated to admit a second channel later.
 */
enum Channel: string
{
    case Email = 'email';
    case Chat = 'chat';
    case Form = 'form';
}
