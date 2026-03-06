<?php

use Illuminate\Database\Migrations\Migration;

// This migration cleaned up the old only_assigned column (v1).
// The module now uses the built-in permissions system instead.
// Kept as a no-op since it already ran.
class AddOnlyAssignedToUsers extends Migration
{
    public function up() {}
    public function down() {}
}
