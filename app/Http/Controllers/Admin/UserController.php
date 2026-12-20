<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Concerns\EscapesLikeWildcards;
use App\Http\Controllers\Concerns\ReadsStringInput;
use App\Http\Controllers\Controller;
use App\Models\JobMatch;
use App\Models\SubscriptionAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    use AuthorizesAdmin;
    use EscapesLikeWildcards;
    use ReadsStringInput;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        $filters = [
            'q' => trim($this->queryString($request, 'q')),
            'premium' => in_array($request->query('premium'), ['yes', 'no'], true) ? $request->query('premium') : '',
            'verified' => in_array($request->query('verified'), ['yes', 'no'], true) ? $request->query('verified') : '',
        ];
        $now = now();

        $users = $this->withActivityCounts(User::query())
            ->when($filters['q'] !== '', fn (Builder $query) => $this->whereAnyLike($query, ['name', 'email'], $filters['q']))
            ->when($filters['premium'] === 'yes', fn (Builder $query) => $this->wherePremium($query, $now))
            ->when($filters['premium'] === 'no', fn (Builder $query) => $query->whereNot(fn (Builder $query) => $this->wherePremium($query, $now)))
            ->when($filters['verified'] === 'yes', fn (Builder $query) => $query->whereNotNull('email_verified_at'))
            ->when($filters['verified'] === 'no', fn (Builder $query) => $query->whereNull('email_verified_at'))
            ->latest()
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, User $user)
    {
        $this->authorizeAdmin($request);

        $user = $this->withActivityCounts(User::query())->findOrFail($user->id);

        return view('admin.users.show', [
            'user' => $user,
            'auditLogs' => SubscriptionAuditLog::query()
                ->where('user_id', $user->id)
                ->latest()
                ->latest('id')
                ->limit(10)
                ->get(),
        ]);
    }

    public function grantPremium(Request $request, User $user)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'plan_id' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $days = (int) ($validated['days'] ?? 30);
        $previousUntil = $user->premium_until;
        $until = Carbon::now()->addDays($days);
        $planId = $validated['plan_id'] ?? 'admin_grant';
        $reason = $validated['reason'] ?? 'Granted manually via Admin panel';
        $adminId = $request->user()?->id;

        DB::transaction(function () use ($user, $until, $planId, $adminId, $reason, $previousUntil, $days): void {
            $user->grantSubscription(
                expiresAt: $until,
                planId: $planId,
                provider: 'admin',
                externalId: 'admin_'.($adminId ?? 'system').'_'.time(),
            );

            SubscriptionAuditLog::create([
                'user_id' => $user->id,
                'admin_id' => $adminId,
                'action' => 'grant',
                'reason' => $reason,
                'previous_premium_until' => $previousUntil,
                'new_premium_until' => $until,
                'metadata' => ['days' => $days, 'plan_id' => $planId],
            ]);
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Premium granted for {$days} days.",
                'user' => [
                    'id' => $user->id,
                    'is_premium' => $user->isPremium(),
                    'premium_until' => $user->premium_until?->toIso8601String(),
                ],
            ]);
        }

        return back()->with('status', "Premium granted to user {$user->id} until {$until->toDateString()}.");
    }

    public function revokePremium(Request $request, User $user)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $previousUntil = $user->premium_until;
        $reason = $validated['reason'] ?? 'Revoked manually via Admin panel';
        $adminId = $request->user()?->id;

        DB::transaction(function () use ($user, $adminId, $reason, $previousUntil): void {
            $user->revokeSubscription();

            SubscriptionAuditLog::create([
                'user_id' => $user->id,
                'admin_id' => $adminId,
                'action' => 'revoke',
                'reason' => $reason,
                'previous_premium_until' => $previousUntil,
                'new_premium_until' => $user->premium_until,
                'metadata' => [],
            ]);
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Premium revoked.',
                'user' => [
                    'id' => $user->id,
                    'is_premium' => $user->isPremium(),
                    'premium_until' => null,
                ],
            ]);
        }

        return back()->with('status', "Premium revoked for user {$user->id}.");
    }

    private function withActivityCounts(Builder $query): Builder
    {
        return $query
            ->withCount(['cvAnalyses', 'generatedCvs'])
            ->addSelect([
                'job_matches_count' => JobMatch::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('job_matches.user_id', 'users.id'),
            ]);
    }

    /**
     * Mirrors User::isPremium(): premium_until wins when set, else the flag.
     */
    private function wherePremium(Builder $query, $now): void
    {
        $query->where(function (Builder $query) use ($now): void {
            // whereNotNull keeps NOT(...) two-valued for the "not premium" filter.
            $query->where(fn (Builder $query) => $query->whereNotNull('premium_until')->where('premium_until', '>', $now))
                ->orWhere(fn (Builder $query) => $query->whereNull('premium_until')->where('is_premium', true));
        });
    }
}
