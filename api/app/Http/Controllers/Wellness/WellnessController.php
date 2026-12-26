<?php

namespace App\Http\Controllers\Wellness;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Wellness\Followups;
use App\Domain\Wellness\Inbox;
use App\Domain\Wellness\Journal;
use App\Domain\Wellness\Payloads\BodyPayload;
use App\Domain\Wellness\Payloads\CheckinPayload;
use App\Domain\Wellness\Payloads\JournalEntryPayload;
use App\Domain\Wellness\Rpe;
use App\Domain\Wellness\Writes\CheckinWrites;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The subjective layer: the morning check-in, session RPE, the journal (with the rows under an
 * injury or an illness, and the Body page that draws them) and the To log sheet. Three stores never
 * merged; thin over App\Domain\Wellness. Every read and write goes through the user scope;
 * another user's activity, entry or row is a 404 and changes nothing.
 */
class WellnessController extends Controller
{
    private function ctx(Request $request): Context
    {
        return Context::for($request->user());
    }

    private function date(string $date): string
    {
        abort_unless(Dates::valid($date), 404);

        return $date;
    }

    /** GET /api/v1/wellness/checkin (today) */
    public function checkinToday(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return response()->json(CheckinPayload::day($ctx, $ctx->today));
    }

    /** GET /api/v1/wellness/checkin/{date} */
    public function checkin(Request $request, string $date): JsonResponse
    {
        return response()->json(CheckinPayload::day($this->ctx($request), $this->date($date)));
    }

    /** PUT /api/v1/wellness/checkin/{date} */
    public function putCheckin(Request $request, string $date): JsonResponse
    {
        return CheckinWrites::put($this->ctx($request), $this->date($date), Input::body($request))->response();
    }

    /** DELETE /api/v1/wellness/checkin/{date} */
    public function deleteCheckin(Request $request, string $date): JsonResponse
    {
        return CheckinWrites::delete($this->ctx($request), $this->date($date))->response();
    }

    /** GET /api/v1/wellness/checkins?from=&to= */
    public function checkins(Request $request): JsonResponse
    {
        return response()->json(CheckinPayload::list($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/wellness/rpe?days=&end= */
    public function rpeList(Request $request): JsonResponse
    {
        return response()->json(Rpe::list($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/wellness/rpe/{activity} */
    public function rpe(Request $request, Activity $activity): JsonResponse
    {
        return response()->json(Rpe::show($this->ctx($request), $activity));
    }

    /** PUT /api/v1/wellness/rpe/{activity} */
    public function putRpe(Request $request, Activity $activity): JsonResponse
    {
        return Rpe::put($this->ctx($request), $activity, Input::body($request))->response();
    }

    /** DELETE /api/v1/wellness/rpe/{activity} */
    public function deleteRpe(Request $request, Activity $activity): JsonResponse
    {
        return Rpe::delete($this->ctx($request), $activity)->response();
    }

    /** GET /api/v1/wellness/journal?type=&from=&to=&open=&q= */
    public function journal(Request $request): JsonResponse
    {
        return response()->json(Journal::list($this->ctx($request), $request->query()));
    }

    /** POST /api/v1/wellness/journal */
    public function storeEntry(Request $request): JsonResponse
    {
        return Journal::create($this->ctx($request), Input::body($request))->response();
    }

    /** GET /api/v1/wellness/body?from=&to= */
    public function body(Request $request): JsonResponse
    {
        return response()->json(BodyPayload::build($this->ctx($request), $request->query()));
    }

    /** GET /api/v1/wellness/journal/closed */
    public function closedEntries(Request $request): JsonResponse
    {
        return response()->json(Journal::closed($this->ctx($request)));
    }

    /** GET /api/v1/wellness/journal/{entry} */
    public function entry(Request $request, JournalEntry $entry): JsonResponse
    {
        return response()->json(JournalEntryPayload::build($this->ctx($request), $entry));
    }

    /** PATCH /api/v1/wellness/journal/{entry} */
    public function updateEntry(Request $request, JournalEntry $entry): JsonResponse
    {
        return Journal::update($this->ctx($request), $entry, Input::body($request))->response();
    }

    /** DELETE /api/v1/wellness/journal/{entry} */
    public function destroyEntry(JournalEntry $entry): JsonResponse
    {
        return Journal::delete($entry)->response();
    }

    /** POST /api/v1/wellness/journal/{entry}/followups */
    public function storeFollowup(Request $request, JournalEntry $entry): JsonResponse
    {
        return Followups::create($this->ctx($request), $entry, Input::body($request))->response();
    }

    /** PATCH /api/v1/wellness/journal/{entry}/followups/{followup} (a row of another entry is a 404) */
    public function updateFollowup(Request $request, JournalEntry $entry, JournalFollowup $followup): JsonResponse
    {
        return Followups::update($this->ctx($request), $entry, $followup, Input::body($request))->response();
    }

    /** DELETE /api/v1/wellness/journal/{entry}/followups/{followup} */
    public function destroyFollowup(Request $request, JournalEntry $entry, JournalFollowup $followup): JsonResponse
    {
        return Followups::delete($this->ctx($request), $entry, $followup)->response();
    }

    /** GET /api/v1/wellness/inbox */
    public function inbox(Request $request): JsonResponse
    {
        return response()->json(Inbox::build($this->ctx($request)));
    }

    /** PUT /api/v1/wellness/inbox/{kind}/{ident} {state} */
    public function closeItem(Request $request, string $kind, string $ident): JsonResponse
    {
        return Inbox::close($this->ctx($request), Inbox::key($kind, $ident), Input::body($request))->response();
    }

    /** DELETE /api/v1/wellness/inbox/{kind}/{ident} (undo: open again) */
    public function reopenItem(Request $request, string $kind, string $ident): JsonResponse
    {
        return Inbox::reopen($this->ctx($request), Inbox::key($kind, $ident))->response();
    }
}
