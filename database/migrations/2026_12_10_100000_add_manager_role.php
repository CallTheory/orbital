<?php

declare(strict_types=1);

use App\Support\ManagerRole;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the built-in `manager` platform role to existing sites. Seeders
 * only run on a first install, so without this an upgraded site would
 * never get the role. On a fresh install the permission catalogue is
 * seeded after migrations; ManagerRole::ensure() fills in the
 * permissions then.
 */
return new class extends Migration
{
    public function up(): void
    {
        ManagerRole::ensure();
    }

    public function down(): void
    {
        // Left in place: users may already hold the role.
    }
};
