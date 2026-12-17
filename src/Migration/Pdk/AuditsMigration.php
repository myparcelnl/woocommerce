<?php

declare(strict_types=1);

namespace MyParcelNL\WooCommerce\Migration\Pdk;

use MyParcelNL\WooCommerce\Database\Contract\WpDatabaseServiceInterface;

final class AuditsMigration extends AbstractPdkMigration
{
    private WpDatabaseServiceInterface $databaseService;

    public function __construct(WpDatabaseServiceInterface $databaseService)
    {
        $this->databaseService = $databaseService;
    }

    public function down(): void
    {
        // Nothing to do here
    }

    /**
     * @return void
     */
    public function up(): void
    {
        $this->databaseService->createAuditsTable();
    }
}
