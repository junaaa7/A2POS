<?php

namespace App\Domain\Tenant;

class TenantContext
{
    private ?int $tenantId = null;
    private ?int $storeId = null;
    private ?int $branchId = null;

    public function set(?int $tenantId, ?int $storeId = null, ?int $branchId = null): void
    {
        $this->tenantId = $tenantId;
        $this->storeId = $storeId;
        $this->branchId = $branchId;
    }

    public function tenantId(): ?int
    {
        return $this->tenantId;
    }

    public function storeId(): ?int
    {
        return $this->storeId;
    }

    public function branchId(): ?int
    {
        return $this->branchId;
    }

    public function hasTenant(): bool
    {
        return $this->tenantId !== null;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->storeId = null;
        $this->branchId = null;
    }
}