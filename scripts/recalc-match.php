<?php

declare(strict_types=1);

// Пересчёт процентов соответствия камер и объективов сценариям (camera_use_cases.match, lens_use_cases.match).
// Запускается автоматически после импорта; вручную — после правки весов в CameraMatcher / LensMatcher:
//   php scripts/recalc-match.php

require __DIR__ . '/../config/bootstrap.php';

use App\Database;
use App\Scoring\MatchRecalculator;

$pdo = Database::connection();
$pdo->beginTransaction();
try {
    $counts = (new MatchRecalculator($pdo))->recalculate();
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo "Recalculated {$counts['cameras']} camera and {$counts['lenses']} lens use-case matches.\n";
