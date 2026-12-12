<?php

namespace Seat\Kassie\Calendar\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Seat\Eseye\Exceptions\EsiScopeAccessDeniedException;
use Seat\Kassie\Calendar\Http\Controllers\Concerns\ValidatesPapAccess;
use Seat\Kassie\Calendar\Models\Attendee;
use Seat\Kassie\Calendar\Models\Operation;
use Seat\Kassie\Calendar\Models\Pap;
use Seat\Kassie\Calendar\Models\PapAdjustment;
use Seat\Kassie\Calendar\Models\Tag;
use Seat\Kassie\Calendar\Services\PapFleet;
use Seat\Services\Contracts\EsiClient;
use Seat\Services\Exceptions\SettingException;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\Acl\Role;

/**
 * Class OperationController
 * @package Seat\Kassie\Calendar\Http\Controllers
 */
class OperationController extends Controller
{
    use ValidatesPapAccess;

    /**
     * OperationController constructor.
     */
    public function __construct()
    {
        $this->middleware('can:calendar.view')->only('index');
        $this->middleware('can:calendar.create')->only('store');
    }

    /**
     * @param Request $request
     * @return Factory|View
     * @throws SettingException
     */
    public function index(Request $request): Factory|View
    {
        $tags = Tag::all()->sortBy('order');

        $roles = Role::orderBy('title')->get();
        $user_characters = auth()->user()->characters->sortBy('name');
        $main_character = auth()->user()->main_character;

        if ($main_character != null) {
            $main_character->main = true;
            $user_characters = $user_characters->reject(fn($character): bool => $character->character_id == $main_character->character_id);
            $user_characters->prepend($main_character);
        }

        return view('calendar::operation.index', [
            'roles' => $roles,
            'characters' => $user_characters,
            'default_op' => $request->id ?: 0,
            'tags' => $tags,
        ]);
    }

    /**
     * @param Request $request
     * @throws ValidationException
     */
    public function store(Request $request): void
    {
        $this->validate($request, [
            'title' => 'required',
            'fc' => 'required',
            'importance' => 'required|between:0,5',
            'known_duration' => 'required',
            'time_start' => 'required_without_all:time_start_end|date|after_or_equal:today',
            'time_start_end' => 'required_without_all:time_start'
        ]);

        $operation = new Operation($request->all());
        $tags = [];

        foreach ($request->toArray() as $name => $value) {
            if (empty($value)) {
                $operation->{$name} = null;
            } else if (str_contains($name, 'checkbox-')) {
                $tags[] = $value;
            }
        }

        if ($request->known_duration == "no")
            $operation->start_at = Carbon::parse($request->time_start);
        else {
            $dates = explode(" - ", (string)$request->time_start_end);
            $operation->start_at = Carbon::parse($dates[0]);
            $operation->end_at = Carbon::parse($dates[1]);
        }
        $operation->start_at = Carbon::parse($operation->start_at);

        if ($request->importance == 0)
            $operation->importance = 0;

        $operation->user()->associate(auth()->user());

        $operation->save();

        $operation->tags()->attach($tags);
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     * @throws ValidationException
     */
    public function update(Request $request): RedirectResponse
    {
        $this->validate($request, [
            'title' => 'required',
            'fc' => 'required',
            'importance' => 'required|between:0,5',
            'known_duration' => 'required',
            'time_start' => 'required_without_all:time_start_end|date|after_or_equal:today',
            'time_start_end' => 'required_without_all:time_start'
        ]);

        $operation = Operation::find($request->operation_id);
        $tags = [];

        if (auth()->user()->can('calendar.update_all') || $operation->user->id == auth()->user()->id) {
            foreach ($request->toArray() as $name => $value) {
                if (empty($value)) {
                    $operation->{$name} = null;
                } else if (str_contains($name, 'checkbox-')) {
                    $tags[] = $value;
                }
            }

            $operation->title = $request->title;
            $operation->role_name = ($request->role_name == "") ? null : $request->role_name;
            $operation->importance = $request->importance;
            $operation->description = $request->description;
            $operation->staging_sys = $request->staging_sys;
            $operation->staging_info = $request->staging_info;
            $operation->staging_sys_id = $request->staging_sys_id == null ? null : $request->staging_sys_id;
            $operation->fc = $request->fc;
            $operation->fc_character_id = $request->fc_character_id == null ? null : $request->fc_character_id;

            if ($request->known_duration == "no") {
                $operation->start_at = Carbon::parse($request->time_start);
                $operation->end_at = null;
            } else {
                $dates = explode(" - ", (string)$request->time_start_end);
                $operation->start_at = Carbon::parse($dates[0]);
                $operation->end_at = Carbon::parse($dates[1]);
            }

            $operation->start_at = Carbon::parse($operation->start_at);

            if ($request->importance == 0)
                $operation->importance = 0;

            $operation->save();

            $operation->tags()->sync($tags);

            return redirect()->route('operation.index');
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /**
     * @param $operation_id
     * @return JsonResponse|RedirectResponse
     */
    public function find($operation_id): JsonResponse|RedirectResponse
    {
        if (auth()->user()->can('calendar.view')) {
            $operation = Operation::find($operation_id)->load('tags');

            if (!$operation->isUserGranted(auth()->user()))
                return redirect()->back()->with('error', 'You are not granted to this operation !');

            return response()->json($operation);
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function delete(Request $request): RedirectResponse
    {
        $operation = Operation::find($request->operation_id);

        if ((auth()->user()->can('calendar.delete_all') || $operation->user->id == auth()->user()->id) && $operation != null) {
            if (!$operation->isUserGranted(auth()->user()))
                return redirect()->back()->with('error', 'You are not granted to this operation !');

            // 删除行动时同步撤回关联的 PAP 与审查记录
            Pap::where('operation_id', $operation->id)->delete();
            PapAdjustment::where('operation_id', $operation->id)->delete();

            Operation::destroy($operation->id);
            return redirect()->route('operation.index');
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function close(Request $request): RedirectResponse
    {
        $operation = Operation::find($request->operation_id);
        if ((auth()->user()->can('calendar.close_all') || $operation->user->id == auth()->user()->id) && $operation != null) {
            $operation->end_at = Carbon::now('UTC');
            $operation->save();
            return redirect()->route('operation.index');
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function cancel(Request $request): RedirectResponse
    {
        $operation = Operation::find($request->operation_id);
        if ((auth()->user()->can('calendar.close_all') || $operation->user->id == auth()->user()->id) && $operation != null) {
            $this->changeStatus($operation, true);

            return redirect()->route('operation.index');
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function activate(Request $request): RedirectResponse
    {
        $operation = Operation::find($request->operation_id);
        if ((auth()->user()->can('calendar.close_all') || $operation->user->id == auth()->user()->id) && $operation != null) {
            $this->changeStatus($operation, false);
            return redirect()->route('operation.index');
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    private function changeStatus(Operation $operation, bool $status): void
    {
        $operation->timestamps = false;
        $operation->is_cancelled = $status;
        $operation->save();
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function subscribe(Request $request): RedirectResponse
    {
        $operation = Operation::find($request->operation_id);

        if ($operation != null) {

            if (!$operation->isUserGranted(auth()->user()))
                return redirect()->back()->with('error', 'You are not granted to this operation !');

            if ($operation->status == "incoming") {
                Attendee::updateOrCreate(
                    [
                        'operation_id' => $request->operation_id,
                        'character_id' => $request->character_id
                    ],
                    [
                        'user_id' => auth()->user()->id,
                        'status' => $request->status,
                        'comment' => $request->comment
                    ]
                );
                return redirect()->route('operation.index');
            }
        }

        return redirect()
            ->back()
            ->with('error', 'An error occurred while processing the request.');
    }

    /** Both steps resolve the FC and request the roster independently. */
    private function readFleet(int $operationId, ?string $expectedFleetId = null): array|JsonResponse
    {
        $check = $this->validatePapAccess($operationId);
        if ($check instanceof JsonResponse) {
            return $check;
        }

        ['operation' => $operation, 'token' => $token] = $check;
        try {
            $fleet = new PapFleet(app(EsiClient::class), $token);
            $fleetId = $fleet->currentId();
            if ($expectedFleetId !== null && $expectedFleetId !== (string) $fleetId) {
                return response()->json(['status' => 'error', 'message' => trans('calendar::paps.pap_fleet_changed')], 409);
            }
            $members = $fleet->members($fleetId);

            return compact('operation', 'fleet', 'fleetId', 'members');
        } catch (\Throwable $e) {
            $denied = $e instanceof EsiScopeAccessDeniedException || $e->getCode() === 403;
            $key = match (true) {
                $e instanceof EsiScopeAccessDeniedException => 'pap_scope_error',
                $denied => 'pap_fleet_denied',
                $e->getCode() === 404 => 'pap_no_fleet',
                default => 'pap_fleet_error',
            };
            $message = trans('calendar::paps.' . $key);
            Log::warning('PAP: fleet read failed', [
                'operation' => $operationId, 'exception' => $e::class, 'code' => $e->getCode(),
            ]);
            if ($expectedFleetId !== null && isset($fleetId)) {
                $this->updateFleetMotd($fleet, $fleetId, $operation, 0, $message);
            }

            return response()->json(['status' => 'error', 'message' => $message], $denied ? 403 : 400);
        }
    }

    public function papsPreview(int $operation_id): JsonResponse
    {
        $result = $this->readFleet($operation_id);
        if ($result instanceof JsonResponse) {
            return $result;
        }

        ['fleetId' => $fleetId, 'members' => $members] = $result;
        $existingIds = Pap::where('operation_id', $operation_id)->pluck('character_id');
        $newMembers = $members->except($existingIds->all());

        // 服务端解析角色名
        $characterNames = \Seat\Eveapi\Models\Character\CharacterInfo::whereIn(
            'character_id', $newMembers->pluck('character_id')
        )->pluck('name', 'character_id');

        return response()->json([
            'status' => 'success',
            'fleet_id' => (string) $fleetId,
            'is_first_time' => $existingIds->isEmpty(),
            'total_in_fleet' => $members->count(),
            'already_issued' => $existingIds->count(),
            'new_count' => $newMembers->count(),
            'new_members' => $newMembers->map(fn($m) => [
                'character_id' => $m->character_id,
                'name' => $characterNames->get($m->character_id, 'Unknown #' . $m->character_id),
            ])->values(),
        ]);
    }

    public function papsConfirm(Request $request, int $operation_id): RedirectResponse
    {
        $expectedId = $request->input('fleet_id');
        if (!is_string($expectedId) || !ctype_digit($expectedId)) {
            return redirect()->back()->with('error', trans('calendar::paps.pap_fleet_changed'));
        }
        $result = $this->readFleet($operation_id, $expectedId);
        if ($result instanceof JsonResponse) {
            return redirect()->back()->with('error', $result->getData()->message ?? 'Error');
        }

        ['operation' => $operation, 'fleet' => $fleet, 'fleetId' => $fleetId, 'members' => $members] = $result;
        $count = $members->count();
        // Serialize confirmations for this operation only. No ESI calls inside the transaction.
        $newCount = DB::transaction(function () use ($operation, $members) {
            $locked = Operation::with('tags')->lockForUpdate()->find($operation->id);
            if (!$locked || $locked->fc_character_id != $operation->fc_character_id || !$locked->isUserGranted(auth()->user())) {
                return null;
            }
            $operation->setRelation('tags', $locked->tags);

            return Pap::issueFleet($locked, $members);
        });
        if ($newCount === null) {
            return redirect()->back()->with('error', trans('calendar::paps.pap_fleet_changed'));
        }

        Log::info("PAP: issued for operation {$operation_id}, fleet {$fleetId}, total {$count}, new {$newCount}");
        if ($newCount > 0) {
            $this->updateFleetMotd($fleet, $fleetId, $operation, $count);
        }

        return redirect()->back()->with('success', trans('calendar::paps.pap_issued_success', ['count' => $newCount, 'total' => $count]));
    }

    private function updateFleetMotd(
        PapFleet $fleet,
        int $fleetId,
        Operation $operation,
        int $count,
        ?string $error = null
    ): void {
        try {
            if (!$fleet->canWriteMotd()) {
                return;
            }
            $motd = $error === null
                ? $this->buildSuccessMotd($operation, $count)
                : $this->buildErrorMotd($operation, $error);
            $fleet->setMotd($fleetId, $motd);
            Log::info('PAP: fleet MOTD updated for fleet ' . $fleetId);
        } catch (\Throwable $e) {
            Log::warning('PAP: failed to update fleet MOTD', ['fleet' => $fleetId, 'exception' => $e::class, 'code' => $e->getCode()]);
        }
    }

    private function motdColor(string $key, string $default): string
    {
        return '0xff' . (setting('kassie.calendar.' . $key, true) ?: $default);
    }

    private function buildSuccessMotd(Operation $operation, int $count): string
    {
        $time = carbon()->format('Y-m-d H:i');
        $title = $operation->title;
        $papValue = $operation->tags->max('quantifier') ?? 0;
        $analytics = $operation->tags->pluck('analytics')->filter()->unique()
            ->map(fn($a) => trans('calendar::seat.' . $a) !== 'calendar::seat.' . $a ? trans('calendar::seat.' . $a) : $a)
            ->implode(', ') ?: 'N/A';

        $cHeader  = $this->motdColor('motd_color_header', '00ff00');
        $cFleet   = $this->motdColor('motd_color_fleet', 'ffffff');
        $cMembers = $this->motdColor('motd_color_members', 'ffff00');
        $cPap     = $this->motdColor('motd_color_pap_value', 'ffff00');
        $cType    = $this->motdColor('motd_color_pap_type', '00ffff');
        $cTime    = $this->motdColor('motd_color_time', '00ff00');

        $footerText  = setting('kassie.calendar.motd_footer_text', true) ?: '';
        $footerColor = $this->motdColor('motd_footer_color', 'ffff00');

        $motd = "\n<color={$cHeader}>✦ PAP Issued ✦</color>"
            . "\n<color={$cFleet}>" . trans('calendar::paps.motd_fleet') . "</color> " . $title
            . "\n<color={$cFleet}>" . trans('calendar::paps.motd_members') . "</color> <color={$cMembers}>" . $count . "</color>"
            . "\n<color={$cFleet}>" . trans('calendar::paps.motd_pap_value') . "</color> <color={$cPap}>" . $papValue . "</color>"
            . "\n<color={$cType}>" . trans('calendar::paps.motd_type') . "</color> [" . $analytics . "]"
            . "\n<color={$cTime}>" . trans('calendar::paps.motd_time') . "</color> " . $time . " EVE";

        if ($footerText !== '') {
            $motd .= "\n<color={$footerColor}>" . $footerText . "</color>";
        }

        return $motd;
    }

    private function buildErrorMotd(Operation $operation, string $errorMessage): string
    {
        $time = carbon()->format('Y-m-d H:i');
        $title = $operation->title;

        $cError  = $this->motdColor('motd_color_error', 'ff0000');
        $cFleet  = $this->motdColor('motd_color_fleet', 'ffffff');
        $cTime   = $this->motdColor('motd_color_time', '00ff00');

        $footerText  = setting('kassie.calendar.motd_footer_text', true) ?: '';
        $footerColor = $this->motdColor('motd_footer_color', 'ffff00');

        $motd = "\n<color={$cError}>✦ " . trans('calendar::paps.motd_error_title') . " ✦</color>"
            . "\n<color={$cFleet}>" . trans('calendar::paps.motd_fleet') . "</color> " . $title
            . "\n<color={$cError}>" . $errorMessage . "</color>"
            . "\n<color={$cTime}>" . trans('calendar::paps.motd_time') . "</color> " . $time . " EVE";

        if ($footerText !== '') {
            $motd .= "\n<color={$footerColor}>" . $footerText . "</color>";
        }

        return $motd;
    }
}
