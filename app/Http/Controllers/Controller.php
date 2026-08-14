<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    // Laravel 11 emptied this base class; $this->authorize() is opt-in now
    // rather than inherited from a framework controller.
    use AuthorizesRequests;
}
