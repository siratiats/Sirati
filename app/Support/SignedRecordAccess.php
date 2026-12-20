<?php

namespace App\Support;

use App\Services\Admin\AdminAllowList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class SignedRecordAccess
{
    public static function authorize(Request $request, Model $record, string $ownerColumn = 'user_id'): void
    {
        // Support both relative mode (used by mobile API resources via URL::temporarySignedRoute(..., false)
        // with prepended public app host) and absolute mode (used by web routes and SignedRecordAccess::temporaryUrl),
        // while ignoring allowed client query filters ('template', 'language').
        if ($request->hasValidSignatureWhileIgnoring(['template', 'language'], false) ||
            $request->hasValidSignatureWhileIgnoring(['template', 'language']) ||
            $request->hasValidSignature(false) ||
            $request->hasValidSignature()) {
            return;
        }

        $user = $request->user();
        $ownerId = $record->{$ownerColumn} ?? null;
        $userId = $user?->id;
        if ($userId !== null && $ownerId !== null && (int) $userId === (int) $ownerId) {
            return;
        }

        // Verified admins explicitly listed in ADMIN_EMAILS may inspect user records from the admin panel.
        if ($user !== null && $user->email_verified_at !== null && app(AdminAllowList::class)->allowsExplicitly($user->email)) {
            return;
        }

        abort(403);
    }

    public static function temporaryUrl(string $routeName, array $parameters, int $days = 7): string
    {
        return URL::temporarySignedRoute($routeName, now()->addDays($days), $parameters);
    }
}
