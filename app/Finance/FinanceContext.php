<?php

namespace App\Finance;

use App\Models\FinanceScope;
use App\Models\Project;
use InvalidArgumentException;

final readonly class FinanceContext
{
    private function __construct(
        private string $type,
        private ?int $projectId,
        private ?int $financeScopeId,
    ) {
        if ($projectId !== null && $projectId <= 0) {
            throw new InvalidArgumentException('Project context requires a positive project id.');
        }

        if ($financeScopeId !== null && $financeScopeId <= 0) {
            throw new InvalidArgumentException('Finance scope context requires a positive scope id.');
        }
    }

    public static function organization(FinanceScope|int $scope): self
    {
        $scopeId = $scope instanceof FinanceScope ? $scope->getKey() : $scope;

        return new self('organization', null, (int) $scopeId);
    }

    public static function personal(FinanceScope|int $scope): self
    {
        $scopeId = $scope instanceof FinanceScope ? $scope->getKey() : $scope;

        return new self('personal', null, (int) $scopeId);
    }

    public static function team(FinanceScope|int $scope): self
    {
        $scopeId = $scope instanceof FinanceScope ? $scope->getKey() : $scope;

        return new self('team', null, (int) $scopeId);
    }

    public static function project(Project|FinanceScope|int $project): self
    {
        if ($project instanceof Project) {
            return new self('project', (int) $project->getKey(), (int) $project->finance_scope_id);
        }

        if ($project instanceof FinanceScope) {
            $projectId = Project::query()
                ->where('finance_scope_id', $project->getKey())
                ->value('id');

            return new self('project', $projectId === null ? null : (int) $projectId, (int) $project->getKey());
        }

        return new self('project', (int) $project, null);
    }

    public function isGlobal(): bool
    {
        return $this->type === 'organization' && $this->projectId === null;
    }

    public function isProject(): bool
    {
        return $this->type === 'project';
    }

    public function isPersonal(): bool
    {
        return $this->type === 'personal';
    }

    public function isTeam(): bool
    {
        return $this->type === 'team';
    }

    public function projectId(): ?int
    {
        return $this->projectId;
    }

    public function financeScopeId(): int
    {
        if ($this->financeScopeId !== null) {
            return $this->financeScopeId;
        }

        if ($this->isProject() && $this->projectId !== null) {
            $scopeId = Project::query()
                ->whereKey($this->projectId)
                ->value('finance_scope_id');

            if ($scopeId !== null) {
                return (int) $scopeId;
            }
        }

        throw new InvalidArgumentException('Unable to resolve finance scope id for finance context.');
    }

    public function type(): string
    {
        return $this->type;
    }
}
