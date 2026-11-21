<?php
declare(strict_types=1);

// Migrate (UI-1): the step header, then edit/views/migrate/step-<n>.php.
// Needs the dashboard variables plus $flow, $step, $steps, $migration, $suggestedSource.
if (!isset($appUrl, $user, $flow, $step)) {
    http_response_code(404);
    exit;
}

$facts = $flow->facts();
?>
<main class="wysite-dashboard wysite-migrate">
  <?php include __DIR__ . '/migrate/header.php'; ?>
  <?php include __DIR__ . '/migrate/step-' . (int) $step . '.php'; ?>
</main>
