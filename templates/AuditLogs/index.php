<?php
/**
 * The audit log: who created, changed or deleted what, and when. Read only.
 *
 * @var \App\View\AppView $this
 * @var iterable<\App\Model\Entity\AuditLog> $logs
 * @var array{from: string, to: string, user: string, action: string, source: string, entity_id: string, ip: string, q: string, request: string} $filters
 * @var bool $filtered
 * @var array<string, string> $actionOptions
 * @var array<string, string> $userOptions
 * @var array<string, string> $sourceOptions
 * @var int $retentionDays
 * @var int|null $retentionConfigId
 */

use App\Model\Entity\AuditLog;

$this->assign('title', __('Audit Log'));

$badges = [
    AuditLog::ACTION_CREATE => 'badge-success',
    AuditLog::ACTION_UPDATE => 'badge-primary',
    AuditLog::ACTION_DELETE => 'badge-danger',
    AuditLog::ACTION_BULK_UPDATE => 'badge-info',
    AuditLog::ACTION_BULK_DELETE => 'badge-danger',
    AuditLog::ACTION_LOGIN => 'badge-secondary',
    AuditLog::ACTION_LOGIN_FAILED => 'badge-warning',
    AuditLog::ACTION_LOGOUT => 'badge-secondary',
    AuditLog::ACTION_PURGE => 'badge-dark',
];

// A logged value, short enough for one cell.
$show = function (mixed $value, int $max = 40): string {
    if ($value === null) {
        return '∅';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    $value = (string)$value;
    if ($value === '') {
        return '""';
    }

    return mb_strlen($value) > $max ? mb_substr($value, 0, $max) . '…' : $value;
};
?>
<div class="content-page-wrap">
    <div class="score-toolbar">
        <div class="score-title-group">
            <h1 class="score-title"><i class="fas fa-clipboard-list text-primary mr-2"></i><?= __('Audit Log') ?></h1>
            <p class="cycle-subtitle"><?= __('Who created, changed or deleted what on the site, and when. Entries cannot be changed or deleted.') ?></p>
        </div>
        <div class="toolbar-actions text-muted small">
            <i class="fas fa-history mr-1"></i>
            <?php if ($retentionDays === 0): ?>
                <?= __('Kept forever') ?>
            <?php else: ?>
                <?= __('Kept for {0} days', $retentionDays) ?>
            <?php endif; ?>
            <?php if ($retentionConfigId !== null): ?>
                &middot; <?= $this->Html->link(__('Edit'), ['controller' => 'Config', 'action' => 'edit', $retentionConfigId]) ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card card-outline card-primary">
        <div class="card-header">
            <h3 class="card-title font-weight-bold"><i class="fas fa-search text-primary mr-2"></i><?= __('Search') ?></h3>
        </div>
        <div class="card-body border-bottom">
            <?= $this->Form->create(null, ['type' => 'get', 'valueSources' => ['query']]) ?>
            <div class="form-row">
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-from"><?= __('From (UTC)') ?></label>
                    <?= $this->Form->date('from', ['value' => $filters['from'], 'id' => 'audit-from', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-to"><?= __('To (UTC)') ?></label>
                    <?= $this->Form->date('to', ['value' => $filters['to'], 'id' => 'audit-to', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-user"><?= __('User') ?></label>
                    <?= $this->Form->select('user', $userOptions, ['empty' => __('Any user'), 'value' => $filters['user'], 'id' => 'audit-user', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-action"><?= __('Action') ?></label>
                    <?= $this->Form->select('action', $actionOptions, ['empty' => __('Any action'), 'value' => $filters['action'], 'id' => 'audit-action', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-source"><?= __('Area') ?></label>
                    <?= $this->Form->select('source', $sourceOptions, ['empty' => __('Any area'), 'value' => $filters['source'], 'id' => 'audit-source', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-entity"><?= __('Record ID') ?></label>
                    <?= $this->Form->text('entity_id', ['value' => $filters['entity_id'], 'id' => 'audit-entity', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-12 col-md-6">
                    <label class="small mb-1" for="audit-q"><?= __('Text') ?></label>
                    <?= $this->Form->text('q', ['value' => $filters['q'], 'id' => 'audit-q', 'class' => 'form-control form-control-sm', 'placeholder' => __('Record name, user, value or page')]) ?>
                </div>
                <div class="form-group col-6 col-md-2">
                    <label class="small mb-1" for="audit-ip"><?= __('IP') ?></label>
                    <?= $this->Form->text('ip', ['value' => $filters['ip'], 'id' => 'audit-ip', 'class' => 'form-control form-control-sm']) ?>
                </div>
                <div class="form-group col-6 col-md-4 d-flex align-items-end" style="gap: 8px;">
                    <?php if ($filters['request'] !== ''): ?>
                        <?= $this->Form->hidden('request', ['value' => $filters['request']]) ?>
                    <?php endif; ?>
                    <?= $this->Form->button('<i class="fas fa-filter mr-1"></i>' . __('Filter'), ['class' => 'btn btn-primary btn-sm', 'escapeTitle' => false]) ?>
                    <?php if ($filtered): ?>
                        <?= $this->Html->link(__('Clear'), ['action' => 'index'], ['class' => 'btn btn-link btn-sm']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($filters['request'] !== ''): ?>
                <p class="small text-muted mb-0">
                    <i class="fas fa-link mr-1"></i><?= __('Showing only the changes made by one request.') ?>
                </p>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        </div>

        <div class="card-body table-responsive p-0">
            <table class="table table-hover table-sm mb-0">
                <thead>
                    <tr>
                        <th><?= $this->Paginator->sort('AuditLogs.created', __('When (UTC)')) ?></th>
                        <th><?= $this->Paginator->sort('AuditLogs.username', __('User')) ?></th>
                        <th><?= $this->Paginator->sort('AuditLogs.action', __('Action')) ?></th>
                        <th><?= $this->Paginator->sort('AuditLogs.source', __('Area')) ?></th>
                        <th><?= $this->Paginator->sort('AuditLogs.entity_id', __('Record')) ?></th>
                        <th><?= __('Changes') ?></th>
                        <th><?= $this->Paginator->sort('AuditLogs.ip', __('IP')) ?></th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($logs) === 0): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4"><?= __('No entries found.') ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($logs as $log): ?>
                        <?php
                        $fields = $log->fieldChanges();
                        $bulk = $log->bulk();
                        ?>
                        <tr>
                            <td class="text-nowrap"><?= h($log->created->format('Y-m-d H:i:s')) ?></td>
                            <td>
                                <?php if ($log->user_id === null && $log->username === null): ?>
                                    <span class="text-muted"><?= __('System') ?></span>
                                <?php else: ?>
                                    <?= h($log->username ?? '#' . $log->user_id) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $badges[$log->action] ?? 'badge-secondary' ?>">
                                    <?= h($actionOptions[$log->action] ?? $log->action) ?>
                                </span>
                            </td>
                            <td><?= h($log->source) ?></td>
                            <td>
                                <?php if ($log->entity_id !== null): ?>
                                    <span class="text-muted">#<?= h($log->entity_id) ?></span>
                                <?php endif; ?>
                                <?= h($log->entity_label ?? '') ?>
                            </td>
                            <td class="small">
                                <?php if ($bulk !== null): ?>
                                    <?= __('{0} row(s)', (int)($bulk['rows'] ?? 0)) ?>
                                <?php elseif ($log->action === AuditLog::ACTION_UPDATE): ?>
                                    <?php $i = 0; foreach ($fields as $field => $change): ?>
                                        <?php if (++$i > 3) { break; } ?>
                                        <div class="text-break">
                                            <strong><?= h($field) ?></strong>:
                                            <span class="text-danger"><?= h($show($change['old'] ?? null)) ?></span>
                                            &rarr;
                                            <span class="text-success"><?= h($show($change['new'] ?? null)) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (count($fields) > 3): ?>
                                        <span class="text-muted"><?= __('+{0} more', count($fields) - 3) ?></span>
                                    <?php endif; ?>
                                <?php elseif ($fields !== []): ?>
                                    <span class="text-muted"><?= __('{0} field(s)', count($fields)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-nowrap small"><?= h($log->ip ?? '') ?></td>
                            <td class="actions text-nowrap">
                                <?= $this->Html->link(
                                    '<i class="fas fa-eye"></i>',
                                    ['action' => 'view', $log->id],
                                    ['class' => 'btn btn-outline-secondary btn-xs', 'escape' => false, 'title' => __('Details')]
                                ) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center">
            <div class="text-muted small">
                <?= $this->Paginator->counter(__('Page {{page}} of {{pages}}, showing {{current}} record(s) out of {{count}} total')) ?>
            </div>
            <ul class="pagination pagination-sm m-0">
                <?= $this->Paginator->prev('<i class="fas fa-angle-left"></i>', ['escape' => false]) ?>
                <?= $this->Paginator->numbers() ?>
                <?= $this->Paginator->next('<i class="fas fa-angle-right"></i>', ['escape' => false]) ?>
            </ul>
        </div>
    </div>
</div>
