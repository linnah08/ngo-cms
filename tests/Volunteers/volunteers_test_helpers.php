<?php
declare(strict_types=1);

/** Test-only: delete the given volunteers and everything that hangs off them. */
function volunteers_test_cleanup(PDO $pdo, array $volunteer_ids): void
{
    if (!$volunteer_ids) return;
    $in = implode(',', array_map('intval', $volunteer_ids));
    $pdo->exec("DELETE e FROM volunteer_expenses e JOIN volunteer_reports r ON r.id = e.report_id WHERE r.volunteer_id IN ($in)");
    $pdo->exec("DELETE FROM volunteer_reports WHERE volunteer_id IN ($in)");
    $pdo->exec("DELETE FROM volunteer_cases WHERE volunteer_id IN ($in)");
    $pdo->exec("DELETE FROM volunteers WHERE id IN ($in)");
}
