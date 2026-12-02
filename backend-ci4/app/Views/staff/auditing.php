<?php
/**
 * Staff > Log Transaction > Stock count · End-of-day cash count · Stock card (one screen each).
 * Variables from Staff\AuditingController: $screen (card | counts | count_entry | count_review | cash),
 * $backUrl, and that screen's data.
 */
?>
<?= $this->extend('layouts/staff_layout') ?>

<?= $this->section('content') ?>
<?= view('auditing/_styles') ?>
<div class="page-wrap au-page">
    <a href="<?= site_url(ltrim($backUrl, '/')) ?>" class="lt-back"><i class="bi bi-arrow-left"></i> Back</a>

    <?= view('auditing/_' . $screen, $this->getData()) ?>
</div>
<?= $this->endSection() ?>
