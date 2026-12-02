<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\JsonResponse;
use App\Repository\UseCaseRepository;

final class UseCaseController
{
    public function __construct(private readonly UseCaseRepository $useCases)
    {
    }

    /**
     * GET /api/use-cases
     */
    public function index(): JsonResponse
    {
        return new JsonResponse(['data' => $this->useCases->all()]);
    }
}
