<?php
/**
 * Owner > Auditing: Stock Card · Stock Count · Cash Count. Variables from Admin\AuditingController:
 * @var array<string, string> $tabs
 * @var string $tab     card | count | cash
 * @var string $screen  card | counts | count_entry | count_review | cash (and that screen's data)
 */
$tabUrl = static fn (string $key): string => site_url('admin/auditing') . '?tab=' . $key;
?>
<?= $this->extend('layouts/admin_layout') ?>

<?= $this->section('content') ?>
<?= view('auditing/_styles') ?>
<div class="page-wrap au-page">
    <nav class="au-tabs" aria-label="Auditing">
        <?php foreach ($tabs as $key => $label): ?>
            <a class="au-tab<?= $tab === $key ? ' active' : '' ?>" href="<?= esc($tabUrl($key), 'attr') ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (in_array($screen, ['count_entry', 'count_review'], true)): ?>
        <a href="<?= esc($tabUrl('count'), 'attr') ?>" class="lt-back"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back</a>
    <?php endif; ?>

    <?= view('auditing/_' . $screen, $this->getData()) ?>
</div>
<?= $this->endSection() ?>
