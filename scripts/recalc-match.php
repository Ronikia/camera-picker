<?php

declare(strict_types=1);

// Пересчёт процентов соответствия камер сценариям (camera_use_cases.match).
// Запускается автоматически после импорта; вручную — после правки весов в CameraMatcher:
//   php scripts/recalc-match.php

require __DIR__ . '/../config/bootstrap.php';

use App\Database;
use App\Scoring\MatchRecalculator;

$pdo = Database::connection();
$pdo->beginTransaction();
try {
    $count = (new MatchRecalculator($pdo))->recalculate();
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo "Recalculated {$count} camera/use-case matches.\n";
