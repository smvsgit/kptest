<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Support\AuditAppendOnly;
use Illuminate\Support\Facades\DB;

/**
 * Pruning the audit trail, past the guard that exists to stop exactly that.
 *
 * audit_logs is append-only in the database as well as in the model, so the
 * one process allowed to remove rows has to say so first. AuditAppendOnly
 * knows how each engine carries that permission.
 *
 * Nothing is pruned at all until Management approves a retention period;
 * retention_days of 0 means the whole thing is off, which is where it has sat.
 */
class AuditRetentionService
{
    public function run(): array
    {
        $settings = SystemSetting::valueFor('audit.retention', ['retention_days' => 0, 'max_per_run' => 1000]);
        $days = (int) ($settings['retention_days'] ?? 0);
        if ($days <= 0) return ['enabled' => false, 'pruned' => 0];

        // Never prune a trail that cannot be shown to be intact.
        abort_unless(app(AuditIntegrityService::class)->verify()['valid'] ?? false, 409,
            __('messages.backup.audit_chain_failed'));

        $ids = AuditLog::query()
            ->where('created_at', '<', now()->subDays($days))
            ->orderBy('id')
            ->limit(max(1, (int) ($settings['max_per_run'] ?? 1000)))
            ->pluck('id');

        if ($ids->isEmpty()) return ['enabled' => true, 'pruned' => 0];

        $pruned = $this->pruneWithBypass($ids->all());

        $settings['last_run_at'] = now()->toIso8601String();
        SystemSetting::put('audit.retention', $settings);

        return ['enabled' => true, 'pruned' => $pruned];
    }

    /** @param array<int,int> $ids */
    private function pruneWithBypass(array $ids): int
    {
        return AuditAppendOnly::withBypass(
            fn () => DB::table('audit_logs')->whereIn('id', $ids)->delete()
        );
    }
}
