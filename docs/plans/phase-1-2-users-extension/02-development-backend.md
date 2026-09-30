# Backend implementation: Phase 1.2 Users Extension

Created: database/migrations/2026_09_30_002429_add_is_active_to_users_table.php (boolean, default true, indexed, after password; down drops index then column)
Modified: app/Models/User.php (HasRoles, fillable, boolean cast, $attributes default, isOwner/isStaff via Role enum, PHPDoc); database/factories/UserFactory.php (is_active in definition, inactive/owner/staff states, private withRole using findOrCreate + syncRoles in afterCreating)
Deviations: none (approval amendments applied: full migration, no tests).
Lint: pint fixed, phpstan 0 errors; Auth/Settings/Unit suites pass (46 passed, 3 skipped).
Inertia contract: no new renders; auth.user now serializes is_active (bool).
