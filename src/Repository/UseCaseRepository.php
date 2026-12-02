<?php

declare(strict_types=1);

namespace App\Repository;

use App\Scoring\CameraMatcher;
use PDO;

final class UseCaseRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Все сценарии по порядку + сколько камер им подходит (match >= RELEVANT_MIN).
     *
     * @return list<array{slug: string, name: string, description: ?string, cameras_count: int}>
     */
    public function all(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.slug, u.name, u.description,
                    count(cu.camera_id) AS cameras_count
               FROM use_cases u
               LEFT JOIN camera_use_cases cu ON cu.use_case_id = u.id AND cu.match >= :min_match
              GROUP BY u.id
              ORDER BY u.sort_order, u.name'
        );
        $stmt->bindValue(':min_match', CameraMatcher::RELEVANT_MIN, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function exists(string $slug): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM use_cases WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);

        return $stmt->fetchColumn() !== false;
    }
}
