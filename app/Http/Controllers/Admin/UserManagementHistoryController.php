<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Security;
use App\Models\User;
use App\Models\UserManagementHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class UserManagementHistoryController extends Controller
{
    public function index(Request $request)
    {
        /** @var \App\Models\Admin $admin */
        $admin = auth('admin')->user();
        abort_unless($admin, 403, 'Administrator authentication is required.');
        $isSuperAdmin = $admin->isItAdministrator();

        abort_unless(Schema::hasTable('user_management_histories'), 503, 'User management history is not available because its database table is missing.');

        $query = UserManagementHistory::query();
        if (Schema::hasColumn('user_management_histories', 'created_at')) {
            $query->orderByDesc('created_at');
        }

        // Normal Admin: only student/security operational history is visible.
        // Admin-account lifecycle + role/permission changes are privileged and
        // are excluded server-side (not just hidden in the UI).
        if (! $isSuperAdmin) {
            if (Schema::hasColumn('user_management_histories', 'action')) {
                $query->where(function ($q): void {
                    $q->where('action', 'like', '%Student Account%')
                        ->orWhere('action', 'like', '%Security Account%');
                });
            } else {
                // Fail closed if a legacy database is missing the privilege
                // classification column; never expose privileged history.
                $query->whereRaw('1 = 0');
            }
        }

        // Filters.
        if ($request->filled('action') && Schema::hasColumn('user_management_histories', 'action')) {
            $query->where('action', 'like', '%' . $request->string('action')->toString() . '%');
        }

        if ($request->filled('user_id') && Schema::hasColumn('user_management_histories', 'user_id')) {
            $query->where('user_id', (int) $request->string('user_id')->toString());
        }

        if ($request->filled('performed_by') && Schema::hasColumn('user_management_histories', 'performed_by')) {
            $query->where('performed_by', (int) $request->string('performed_by')->toString());
        }

        if ($request->filled('from') && Schema::hasColumn('user_management_histories', 'created_at')) {
            $query->whereDate('created_at', '>=', $request->string('from')->toString());
        }

        if ($request->filled('to') && Schema::hasColumn('user_management_histories', 'created_at')) {
            $query->whereDate('created_at', '<=', $request->string('to')->toString());
        }

        $history = $query->paginate(15)->withQueryString();

        return view('admin.user-management-history.index', compact('history', 'isSuperAdmin'));
    }

    /**
     * Resolve a user-facing label for a stored user_id based on its numeric
     * range (IDs are allocated per table), with a fallback lookup.
     */
    public static function resolveUserIdLabel(mixed $userId): string
    {
        $userId = (int) $userId;

        if ($userId <= 0) {
            return 'System';
        }

        // Admins and security accounts use small sequential IDs; students are
        // much larger (bulk imports). Look up by explicit range first.
        $admin = Admin::query()->find($userId);
        if ($admin) {
            return $admin->email;
        }

        $security = Security::query()->find($userId);
        if ($security) {
            return $security->email;
        }

        $student = User::query()->find($userId);
        if ($student) {
            return $student->student_number ?: $student->email;
        }

        return 'User #' . $userId;
    }

    /**
     * Resolve a user-facing label for a stored performed_by (admin id).
     */
    public static function resolvePerformedByLabel(mixed $performedBy): string
    {
        $performedBy = (int) $performedBy;

        if ($performedBy <= 0) {
            return 'System';
        }

        $admin = Admin::query()->with('adminInfo')->find($performedBy);

        if ($admin) {
            $name = trim(($admin->adminInfo->firstname ?? '') . ' ' . ($admin->adminInfo->lastname ?? ''));

            return $name ?: $admin->email;
        }

        return 'Admin #' . $performedBy;
    }
}
