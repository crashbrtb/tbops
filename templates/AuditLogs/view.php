<?php
/**
 * One line of the audit log: every field it changed, and the other changes the
 * same request made. Read only.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\AuditLog $log
 * @var list<\App\Model\Entity\AuditLog> $related
 * @var array<string, string> $actionLabels
 */

use App\Model\Entity\AuditLog;

$this->assign('title', __('Audit Log') . ' #' . $log->id);

// A logged value in full.
$show = function (mixed $value): string {
    if ($value === null) {
        return '∅';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_array($value)) {
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    return (string)$value === '' ? '""' : (string)$value;
};
$fields = $log->fieldChanges();
$bulk = $log->bulk();
$isUpdate = $log->action === AuditLog::ACTION_UPDATE;
?>
<div class="content-page-wrap">
    <div class="score-toolbar">
        <div class="score-title-group">
            <h1 class="score-title"><i class="fas fa-clipboard-list text-primary mr-2"></i><?= __('Audit Log') ?> #<?= (int)$log->id ?></h1>
            <p class="cycle-subtitle"><?= __('Entries cannot be changed or deleted.') ?></p>
        </div>
        <div class="toolbar-actions">
            <?= $this->Html->link(
                '<i class="fas fa-arrow-left mr-1"></i>' . __('Back'),
                ['action' => 'index'],
                ['class' => 'btn btn-outline-secondary btn-sm', 'escape' => false]
            ) ?>
        </div>
    </div>

    <div class="card card-outline card-primary">
        <div class="card-body p-0">
            <table class="table table-sm mb-0">
                <tr>
                    <th style="width: 180px;"><?= __('When (UTC)') ?></th>
                    <td><?= h($log->created->format('Y-m-d H:i:s')) ?></td>
                </tr>
                <tr>
                    <th><?= __('User') ?></th>
                    <td>
                        <?php if ($log->user_id === null && $log->username === null): ?>
                            <span class="text-muted"><?= __('System') ?></span>
                        <?php else: ?>
                            <?= h($log->username ?? '') ?>
                            <?php if ($log->user_id !== null): ?>
                                <span class="text-muted">(#<?= (int)$log->user_id ?>)</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><?= __('Action') ?></th>
                    <td><?= h($actionLabels[$log->action] ?? $log->action) ?></td>
                </tr>
                <tr>
                    <th><?= __('Area') ?></th>
                    <td><?= h($log->source) ?></td>
                </tr>
                <?php if ($log->entity_id !== null || $log->entity_label !== null): ?>
                <tr>
                    <th><?= __('Record') ?></th>
                    <td>
                        <?php if ($log->entity_id !== null): ?>
                            <span class="text-muted">#<?= h($log->entity_id) ?></span>
                        <?php endif; ?>
                        <?= h($log->entity_label ?? '') ?>
                        <?php if ($log->entity_id !== null): ?>
                            <?= $this->Html->link(
                                __('History of this record'),
                                ['action' => 'index', '?' => ['source' => $log->source, 'entity_id' => $log->entity_id]],
                                ['class' => 'ml-2 small']
                            ) ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
                <tr>
                    <th><?= __('IP') ?></th>
                    <td><?= h($log->ip ?? '—') ?></td>
                </tr>
                <tr>
                    <th><?= __('Page') ?></th>
                    <td class="text-break"><code><?= h(trim(($log->method ?? '') . ' ' . ($log->url ?? '')) ?: '—') ?></code></td>
                </tr>
            </table>
        </div>
    </div>

    <?php if ($bulk !== null): ?>
    <div class="card card-outline card-info">
        <div class="card-header">
            <h3 class="card-title font-weight-bold"><?= __('{0} row(s)', (int)($bulk['rows'] ?? 0)) ?></h3>
        </div>
        <div class="card-body p-0">
            <table class="table table-sm mb-0">
                <?php foreach ($bulk as $key => $value): ?>
                    <?php if ($key === 'rows') { continue; } ?>
                    <tr>
                        <th style="width: 180px;"><?= h((string)$key) ?></th>
                        <td><pre class="mb-0 text-wrap small"><?= h($show($value)) ?></pre></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($fields !== []): ?>
    <div class="card card-outline card-primary">
        <div class="card-header">
            <h3 class="card-title font-weight-bold"><?= __('Changes') ?></h3>
        </div>
        <div class="card-body table-responsive p-0">
            <table class="table table-sm table-striped mb-0">
                <thead>
                    <tr>
                        <th><?= __('Field') ?></th>
                        <?php if ($log->action !== AuditLog::ACTION_CREATE): ?>
                            <th><?= $isUpdate ? __('Before') : __('Value') ?></th>
                        <?php endif; ?>
                        <?php if ($log->action !== AuditLog::ACTION_DELETE): ?>
                            <th><?= $isUpdate ? __('After') : __('Value') ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fields as $field => $change): ?>
                        <tr>
                            <td class="font-weight-bold text-nowrap"><?= h($field) ?></td>
                            <?php if ($log->action !== AuditLog::ACTION_CREATE): ?>
                                <td class="text-break<?= $isUpdate ? ' text-danger' : '' ?>"><pre class="mb-0 text-wrap small"><?= h($show($change['old'] ?? null)) ?></pre></td>
                            <?php endif; ?>
                            <?php if ($log->action !== AuditLog::ACTION_DELETE): ?>
                                <td class="text-break<?= $isUpdate ? ' text-success' : '' ?>"><pre class="mb-0 text-wrap small"><?= h($show($change['new'] ?? null)) ?></pre></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($related !== []): ?>
    <div class="card card-outline card-secondary">
        <div class="card-header">
            <h3 class="card-title font-weight-bold"><?= __('Other changes in the same request') ?></h3>
        </div>
        <div class="card-body table-responsive p-0">
            <table class="table table-sm table-hover mb-0">
                <tbody>
                    <?php foreach ($related as $other): ?>
                        <tr>
                            <td><?= h($actionLabels[$other->action] ?? $other->action) ?></td>
                            <td><?= h($other->source) ?></td>
                            <td>
                                <?php if ($other->entity_id !== null): ?>
                                    <span class="text-muted">#<?= h($other->entity_id) ?></span>
                                <?php endif; ?>
                                <?= h($other->entity_label ?? '') ?>
                            </td>
                            <td class="text-right">
                                <?= $this->Html->link(__('Details'), ['action' => 'view', $other->id], ['class' => 'small']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>
