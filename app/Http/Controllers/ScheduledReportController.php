<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AuditService;
use App\Services\XlsxService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ScheduledReportController extends Controller
{
    public function index()
    {
        $reports = ScheduledReport::with([
            'recipient:id,name,email,department_id,role,status',
            'runs' => fn ($query) => $query->latest('id')->limit(5),
        ])->latest('id')->get()->map(fn (ScheduledReport $report) => [
            'id' => $report->id,
            'name' => $report->name,
            'report_type' => $report->report_type,
            'frequency' => $report->frequency,
            'format' => $report->format,
            'is_active' => (bool) $report->is_active,
            'recipient_user_id' => $report->recipient_user_id,
            'recipient' => $report->recipient ? ['id' => $report->recipient->id, 'name' => $report->recipient->name, 'email' => $report->recipient->email] : null,
            'department_id' => $report->department_id,
            'last_run_at' => optional($report->last_run_at)->toIso8601String(),
            'next_run_at' => optional($report->next_run_at)->toIso8601String(),
            'runs' => $report->runs->map(fn (ScheduledReportRun $run) => [
                'id' => $run->id,
                'status' => $run->status,
                'row_count' => $run->row_count,
                'error' => $this->safeError($run),
                'started_at' => optional($run->started_at)->toIso8601String(),
                'finished_at' => optional($run->finished_at)->toIso8601String(),
                'download_url' => $run->status === 'completed' && $run->file_path ? route('scheduled-report-runs.download', $run) : null,
            ])->values(),
        ])->values();

        return response()->json([
            'enabled' => (bool) (SystemSetting::valueFor('reports.scheduler', ['enabled' => true])['enabled'] ?? true),
            'reports' => $reports,
            'users' => User::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'email', 'department_id', 'role']),
            'departments' => Department::query()->where('is_active', true)->where('is_system', false)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, AuditService $audit)
    {
        $data = $request->validate($this->rules());
        $recipient = User::findOrFail($data['recipient_user_id']);
        $this->assertRecipientScope($recipient, $data['department_id'] ?? null);
        $report = ScheduledReport::create($data + [
            'created_by' => $request->user()->id,
            'next_run_at' => $this->nextRun($data['frequency']),
        ]);
        $audit->log($request, 'report.schedule.created', $report, __('messages.report.created'));

        if ($request->expectsJson()) {
            return response()->json(['message' => __('messages.report.created'), 'id' => $report->id], 201);
        }
        return back()->with('success', __('messages.report.created'));
    }

    public function update(Request $request, ScheduledReport $scheduledReport, AuditService $audit)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'is_active' => 'sometimes|boolean',
            'report_type' => 'sometimes|in:access,activity,notifications',
            'frequency' => 'sometimes|in:weekly,monthly',
            'format' => 'sometimes|in:csv,xlsx',
            'recipient_user_id' => 'sometimes|exists:users,id',
            'department_id' => 'nullable|exists:departments,id',
            'filters' => 'nullable|array',
        ]);
        $recipient = User::findOrFail($data['recipient_user_id'] ?? $scheduledReport->recipient_user_id);
        $departmentId = array_key_exists('department_id', $data) ? $data['department_id'] : $scheduledReport->department_id;
        $this->assertRecipientScope($recipient, $departmentId);
        if (array_key_exists('frequency', $data) && $data['frequency'] !== $scheduledReport->frequency) {
            $data['next_run_at'] = $this->nextRun($data['frequency']);
        }
        $scheduledReport->update($data);
        $audit->log($request, 'report.schedule.updated', $scheduledReport, __('messages.report.updated'));

        return $request->expectsJson()
            ? response()->json(['message' => __('messages.report.updated')])
            : back()->with('success', __('messages.report.updated'));
    }

    public function destroy(Request $request, ScheduledReport $scheduledReport, AuditService $audit)
    {
        $audit->log($request, 'report.schedule.deleted', $scheduledReport, __('messages.report.deleted'));
        $scheduledReport->delete();
        return $request->expectsJson()
            ? response()->json(['message' => __('messages.report.deleted')])
            : back()->with('success', __('messages.report.deleted'));
    }

    public function run(Request $request, ScheduledReport $scheduledReport, AuditService $audit)
    {
        $run = $this->execute($scheduledReport);
        $audit->log($request, 'report.schedule.ran', $scheduledReport, 'Scheduled report run executed.', ['run_id' => $run->id, 'status' => $run->status]);
        $message = $run->status === 'completed'
            ? 'Scheduled report run completed.'
            : 'Scheduled report run failed: '.($run->error ?: 'unknown error');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'status' => $run->status, 'run_id' => $run->id], $run->status === 'completed' ? 200 : 422);
        }
        return back()->with($run->status === 'completed' ? 'success' : 'warning', $message);
    }

    public function download(Request $request, ScheduledReportRun $run)
    {
        $report = $run->scheduledReport ?? ScheduledReport::findOrFail($run->scheduled_report_id);
        abort_unless($request->user()->role === 'super-admin' || $request->user()->id === $report->recipient_user_id, 403);
        abort_unless($run->status === 'completed' && $run->file_path && Storage::disk('local')->exists($run->file_path), 404);
        return Storage::disk('local')->download($run->file_path);
    }

    public function execute(ScheduledReport $report): ScheduledReportRun
    {
        $run = ScheduledReportRun::create(['scheduled_report_id' => $report->id, 'status' => 'running', 'started_at' => now()]);
        try {
            $recipient = $report->recipient()->first();
            abort_unless($recipient && $recipient->isActive(), 422, __('messages.report.recipient_inactive'));
            if ($report->department_id && $recipient->role !== 'super-admin') {
                abort_unless($recipient->department_id === $report->department_id, 403, __('messages.report.recipient_scope'));
            }
            $rows = $this->rows($report, $recipient);
            $dir = 'scheduled-reports/'.date('Y/m');
            Storage::disk('local')->makeDirectory($dir);
            $name = $dir.'/report-'.$report->id.'-'.date('Ymd-His').'.'.$report->format;
            $absolute = Storage::disk('local')->path($name);
            if ($report->format === 'xlsx') {
                app(XlsxService::class)->write(array_keys($rows[0] ?? ['message' => 'No rows']), array_map('array_values', $rows ?: [['message' => 'No rows']]), $absolute);
            } else {
                $handle = fopen($absolute, 'wb');
                abort_unless($handle !== false, 500, __('messages.report.output_failed'));
                $headers = array_keys($rows[0] ?? ['message' => 'No rows']);
                fputcsv($handle, $headers);
                foreach ($rows as $row) fputcsv($handle, array_values($row));
                fclose($handle);
            }
            $run->update([
                'status' => 'completed',
                'file_path' => $name,
                'checksum_sha256' => hash_file('sha256', $absolute),
                'row_count' => count($rows),
                'finished_at' => now(),
            ]);
            $report->update(['last_run_at' => now(), 'next_run_at' => $this->nextRun($report->frequency)]);
        } catch (\Throwable $exception) {
            // The raw exception text was shown in the portal, exposing SQL and
            // schema detail. Log the detail with a reference the operator can
            // quote, and show them something they can act on.
            $reference = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            \Illuminate\Support\Facades\Log::error("Scheduled report run failed [{$reference}]", [
                'reference' => $reference,
                'scheduled_report_id' => $report->id,
                'run_id' => $run->id,
                'exception' => $exception,
            ]);
            $run->update([
                'status' => 'failed',
                'error' => "This report could not be generated. Quote reference {$reference} when asking an administrator to look into it.",
                'finished_at' => now(),
            ]);
        }
        return $run;
    }

    /**
     * What a failed run is allowed to say on screen.
     *
     * New failures have been written as a safe sentence with a reference since
     * the fix for B06, but the rows that failed *before* that still hold the
     * raw exception - SQL, table names, column names - and the screen was
     * printing them. Reported again on 18 November 2026: "Old failed runs
     * still display raw SQL/internal database details."
     *
     * The stored text is not altered: it is evidence, and an administrator can
     * still read it in the database or the log. It simply does not go to a
     * browser. Anything that looks like a query or a stack frame is replaced
     * by the same sentence a new failure would produce.
     */
    private function safeError(ScheduledReportRun $run): ?string
    {
        $error = trim((string) $run->error);
        if ($error === '' || $run->status !== 'failed') return $error ?: null;

        $looksInternal = (bool) preg_match(
            '/\b(select|insert|update|delete|from|where|join|sqlstate|pdo|exception|stack trace|#\d+\s|\\\\[A-Z]\w+\\\\)/i',
            $error
        );

        return $looksInternal
            ? __('messages.report.run_failed_reference', ['reference' => 'run-'.$run->id])
            : $error;
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'report_type' => 'required|in:access,activity,notifications',
            'frequency' => 'required|in:weekly,monthly',
            'format' => 'required|in:csv,xlsx',
            'recipient_user_id' => 'required|exists:users,id',
            'department_id' => 'nullable|exists:departments,id',
            'filters' => 'nullable|array',
        ];
    }

    private function assertRecipientScope(User $recipient, ?int $departmentId): void
    {
        if (! $recipient->isActive()) {
            throw ValidationException::withMessages(['recipient_user_id' => __('messages.report.recipient_active')]);
        }
        if ($departmentId && $recipient->role !== 'super-admin' && (int) $recipient->department_id !== (int) $departmentId) {
            throw ValidationException::withMessages(['department_id' => __('messages.report.recipient_department')]);
        }
    }

    private function nextRun(string $frequency)
    {
        return $frequency === 'weekly' ? now()->addWeek() : now()->addMonth();
    }

    /**
     * Audit rows for a schedule.
     *
     * The audit table records the actor as user_id and carries no department
     * column; the department comes from the actor. Querying actor_user_id /
     * actor_department_id made every scheduled run fail with an SQL error.
     */
    private function rows(ScheduledReport $report, User $user): array
    {
        $query = \App\Models\AuditLog::query()->with('user:id,name,department_id')->latest('id')->limit(5000);

        if ($user->role !== 'super-admin') $query->where('user_id', $user->id);
        if ($report->department_id) {
            $query->whereIn('user_id', User::where('department_id', $report->department_id)->select('id'));
        }
        if ($report->report_type === 'access') $query->where('event', 'like', '%access%');
        if ($report->report_type === 'notifications') $query->where('event', 'like', '%notification%');

        return $query->get(['id', 'event', 'description', 'user_id', 'created_at'])
            ->map(fn ($row) => [
                'id' => $row->id,
                'event' => $row->event,
                'description' => $row->description,
                'user' => $row->user?->name ?? 'System',
                'department_id' => $row->user?->department_id,
                'created_at' => optional($row->created_at)->toDateTimeString(),
            ])->all();
    }
}
