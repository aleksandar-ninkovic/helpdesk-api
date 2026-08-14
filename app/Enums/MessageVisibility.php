<?php

namespace App\Enums;

enum MessageVisibility: string
{
    /** Part of the exchange with the contact; will be sent outward. */
    case Public = 'public';

    /** An internal note. Shares the thread and its ordering, but never leaves.  */
    case Internal = 'internal';
}
