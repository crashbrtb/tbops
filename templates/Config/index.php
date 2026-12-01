<?php
/**
 * @var \App\View\AppView $this
 * @var array<string, list<\App\Model\Entity\Config>> $sections Section => parameters
 * @var string $section The section open on arrival
 */

use App\Model\Table\ConfigTable;

$this->assign('title', __('System Configurations'));
$this->Breadcrumbs->add([
    ['title' => __('Home'), 'url' => '/'],
    ['title' => __('List Config')],
]);

$sectionInfo = [
    ConfigTable::SECTION_GENERAL => [
        'label' => __('General settings'),
        'icon' => 'fa-sliders-h',
        'hint' => __('Clan identity, appearance, backups and every parameter that has no section of its own.'),
    ],
    ConfigTable::SECTION_BANK => [
        'label' => __('Bank settings'),
        'icon' => 'fa-university',
        'hint' => __('Whether the bank is on, and the fee charged on each kind of transaction.'),
    ],
    ConfigTable::SECTION_CHESTS => [
        'label' => __('Chest settings'),
        'icon' => 'fa-box-open',
        'hint' => __('Cycles, chest retention and how scores are coloured.'),
    ],
];

$configTable = function (array $rows): string {
    ob_start();
    ?>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
                    <th><?= __('Parameter') ?></th>
                    <th><?= __('Value') ?></th>
                    <th class="text-wrap text-left"><?= __('Description') ?></th>
                    <th class="actions text-right"><?= __('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr>
                        <td colspan="4" class="text-center text-muted py-4"><?= __('No configurations found.') ?></td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($rows as $c): ?>
                    <tr>
                        <td>
                            <code class="font-weight-bold text-primary" style="font-size: 0.95rem;"><?= h($c->param) ?></code>
                        </td>
                        <td>
                            <span class="badge badge-light border px-2 py-1 font-weight-bold text-dark text-wrap text-left" style="font-size: 0.9rem; max-width: 22rem; word-break: break-all;">
                                <?= h($c->value) ?>
                            </span>
                        </td>
                        <td class="text-muted small text-wrap text-left"><?= h(__($c->description)) ?></td>
                        <td class="actions text-right text-nowrap">
                            <?= $this->Html->link(
                                '<i class="fas fa-eye"></i>',
                                ['action' => 'view', $c->id],
                                ['class' => 'btn btn-xs btn-outline-primary', 'escape' => false, 'title' => __('View')]
                            ) ?>
                            <?= $this->Html->link(
                                '<i class="fas fa-edit"></i>',
                                ['action' => 'edit', $c->id],
                                ['class' => 'btn btn-xs btn-outline-primary', 'escape' => false, 'title' => __('Edit')]
                            ) ?>
                            <?= $this->Form->postLink(
                                '<i class="fas fa-trash-alt"></i>',
                                ['action' => 'delete', $c->id],
                                [
                                    'class' => 'btn btn-xs btn-outline-danger',
                                    'escape' => false,
                                    'confirm' => __('Are you sure you want to delete parameter {0}?', $c->param),
                                    'title' => __('Delete'),
                                ]
                            ) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php

    return (string)ob_get_clean();
};
?>

<div class="content-page-wrap">
    <div class="score-toolbar">
        <div class="score-title-group">
            <h1 class="score-title">
                <i class="fas fa-cogs text-primary mr-2"></i><?= __('System Configurations') ?>
            </h1>
            <p class="cycle-subtitle">
                <?= __('Global environment settings, feature toggles, and application variables') ?>
            </p>
        </div>
        <div class="toolbar-actions">
            <?= $this->Html->link(
                '<i class="fas fa-plus mr-1"></i> ' . __('New Config'),
                ['action' => 'add'],
                ['class' => 'btn btn-primary btn-sm', 'escape' => false]
            ) ?>
            <?= $this->Html->link(
                '<i class="fas fa-paint-brush mr-1"></i> ' . __('Branding'),
                ['action' => 'branding'],
                ['class' => 'btn btn-default btn-sm', 'escape' => false]
            ) ?>
            <?= $this->Html->link(
                '<i class="fas fa-palette mr-1"></i> ' . __('Theme'),
                ['action' => 'theme'],
                ['class' => 'btn btn-default btn-sm', 'escape' => false]
            ) ?>
            <?= $this->Html->link(
                '<i class="fas fa-tools mr-1"></i> ' . __('Maintenance'),
                ['action' => 'maintenance'],
                ['class' => 'btn btn-outline-warning btn-sm', 'escape' => false]
            ) ?>
        </div>
    </div>

    <div class="card card-primary card-outline card-outline-tabs">
        <div class="card-header p-0 border-bottom-0">
            <ul class="nav nav-tabs" id="config-sections" role="tablist">
                <?php foreach ($sectionInfo as $key => $info): ?>
                    <li class="nav-item">
                        <a class="nav-link<?= $key === $section ? ' active' : '' ?>"
                           id="config-tab-<?= h($key) ?>"
                           href="<?= h($this->Url->build(['action' => 'index', '?' => ['section' => $key]])) ?>"
                           data-toggle="tab"
                           data-target="#config-section-<?= h($key) ?>"
                           data-section="<?= h($key) ?>"
                           role="tab"
                           aria-controls="config-section-<?= h($key) ?>"
                           aria-selected="<?= $key === $section ? 'true' : 'false' ?>">
                            <i class="fas <?= h($info['icon']) ?> mr-1"></i><?= h($info['label']) ?>
                            <span class="badge badge-light border ml-1"><?= count($sections[$key] ?? []) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="card-body p-0">
            <div class="tab-content">
                <?php foreach ($sectionInfo as $key => $info): ?>
                    <div class="tab-pane fade<?= $key === $section ? ' show active' : '' ?>"
                         id="config-section-<?= h($key) ?>"
                         role="tabpanel"
                         aria-labelledby="config-tab-<?= h($key) ?>">
                        <p class="text-muted small px-3 pt-3 mb-2"><?= h($info['hint']) ?></p>

                        <?php if ($key === ConfigTable::SECTION_CHESTS): ?>
                            <div class="px-3 pb-3">
                                <div class="alert alert-light border mb-0">
                                    <i class="fas fa-bullseye text-info mr-1"></i>
                                    <?= __('The chest goals and the goal penalty are set on their own page.') ?>
                                    <?= $this->Html->link(
                                        __('Goal settings'),
                                        ['action' => 'goals'],
                                        ['class' => 'alert-link ml-1']
                                    ) ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?= $configTable($sections[$key] ?? []) ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<script>
    (function () {
        // Remember the open section in the address, so a reload or a shared link opens it again
        document.querySelectorAll('#config-sections [data-section]').forEach(function (tab) {
            tab.addEventListener('click', function () {
                var url = new URL(window.location.href);
                url.searchParams.set('section', tab.getAttribute('data-section'));
                window.history.replaceState(null, '', url.toString());
            });
        });

    })();
</script>
