<?php

namespace App\Enums;

enum UserRole: string
{
    /** Full reach within their own tenant, including every inbox. */
    case Admin = 'admin';

    /** Reaches only the inboxes they've been granted access to. */
    case Agent = 'agent';
}
