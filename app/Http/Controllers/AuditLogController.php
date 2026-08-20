<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AuditLogController extends Controller
{
    /**
     * The tenant's audit trail, newest first.
     *
     * Paginated rather than returned whole: this table only grows, and it is
     * the one screen where "show me everything" is a request someone will
     * genuinely make of a table with a year in it.
     *
     * Filtering is by action and by subject, which are the two questions the
     * log gets asked — "what has been done to our inboxes" and "what happened
     * to this person". Both are served by the indexes the table already has.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', AuditLog::class);

        $entries = AuditLog::query()
            ->with('actor')
            ->when(
                $request->filled('action'),
                fn ($query) => $query->where(
                    'action',
                    $request->enum('action', AuditAction::class)
                )
            )
            ->when(
                $request->filled(['subject_type', 'subject_id']),
                fn ($query) => $query
                    ->where('subject_type', $request->string('subject_type'))
                    ->where('subject_id', $request->integer('subject_id'))
            )
            // created_at is only second-accurate, so a batch written in one
            // request would page unstably on timestamp alone. InnoDB carries
            // the primary key in the secondary index, which makes the id
            // tiebreak free rather than a filesort.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50);

        return AuditLogResource::collection($entries);
    }
}
