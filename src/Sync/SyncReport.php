<?php

declare(strict_types=1);

namespace App\Sync;

final class SyncReport
{
    /** @var SyncAction[] */
    private array $actions = [];

    public readonly string $timestamp;

    public function __construct(
        public readonly string $alcance,
        public readonly bool $dryRun,
        public readonly string $guaraniAdapter,
        public readonly string $moodleAdapter,
    ) {
        $this->timestamp = date('c');
    }

    public function add(SyncAction $action): void
    {
        $this->actions[] = $action;
    }

    /** @return SyncAction[] */
    public function actions(): array
    {
        return $this->actions;
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $counts = [
            'create_category' => 0,
            'create_course' => 0,
            'create_group' => 0,
            'create_user' => 0,
            'update_user' => 0,
            'enrol_user' => 0,
            'suspend_enrolment' => 0,
            'add_group_member' => 0,
            'noop' => 0,
        ];

        foreach ($this->actions as $a) {
            $counts[$a->tipo] = ($counts[$a->tipo] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'alcance' => $this->alcance,
            'modo' => $this->dryRun ? 'dry-run' : 'apply',
            'guarani_adapter' => $this->guaraniAdapter,
            'moodle_adapter' => $this->moodleAdapter,
            'resumen' => $this->summary(),
            'acciones' => array_map(static fn (SyncAction $a): array => $a->toArray(), $this->actions),
        ];
    }

    public function appendToAuditLog(string $auditLogFile): void
    {
        $dir = dirname($auditLogFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $entry = json_encode([
            'timestamp' => $this->timestamp,
            'alcance' => $this->alcance,
            'modo' => $this->dryRun ? 'dry-run' : 'apply',
            'resumen' => $this->summary(),
        ], JSON_UNESCAPED_UNICODE);
        if ($entry !== false) {
            file_put_contents($auditLogFile, $entry . PHP_EOL, FILE_APPEND);
        }
    }
}
