<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\UserGuideService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly AccountDeletionService $deletions,
        private readonly UserGuideService $guides,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'role' => ['sometimes', 'nullable', Rule::in(UserRole::values())],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query()->withCount(['financialAccounts', 'debts', 'dailyTasks']);

        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($builder) use ($term): void {
                $builder->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]);
            });
        }

        if (! empty($filters['role'])) {
            $query->where('role', $filters['role']);
        }

        if (($filters['status'] ?? null) === 'active') {
            $query->where('is_active', true);
        } elseif (($filters['status'] ?? null) === 'inactive') {
            $query->where('is_active', false);
        }

        $users = $query
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->through(fn (User $user): array => $this->payload($user));

        return response()->json([
            'data' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['sometimes', Rule::in(UserRole::values())],
            'is_active' => ['sometimes', 'boolean'],
            'modules' => ['sometimes', 'array', 'min:1'],
            'modules.*' => ['string', 'distinct', Rule::in($this->guides->allowedModules())],
        ]);

        $modules = isset($data['modules'])
            ? $this->guides->normalize($data['modules'])
            : $this->guides->allowedModules();

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'] ?? UserRole::User->value,
            'is_active' => $data['is_active'] ?? true,
            'enabled_modules' => $modules,
        ]);
        $this->guides->initialize($user, $modules);

        return UserResource::make($user)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(User $user): UserResource
    {
        return UserResource::make($user->loadCount(['financialAccounts', 'debts', 'dailyTasks']));
    }

    public function update(Request $request, User $user): UserResource
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'role' => ['sometimes', Rule::in(UserRole::values())],
            'is_active' => ['sometimes', 'boolean'],
            'modules' => ['sometimes', 'array', 'min:1'],
            'modules.*' => ['string', 'distinct', Rule::in($this->guides->allowedModules())],
        ]);

        $this->guardLastSuperAdmin($user, $data);

        $previousModules = $user->enabledModules();

        if (array_key_exists('modules', $data)) {
            $data['enabled_modules'] = $this->guides->normalize($data['modules']);
            unset($data['modules']);
        }

        $user->update($data);

        if (array_key_exists('enabled_modules', $data)) {
            $this->guides->syncForModules($user, $previousModules, $data['enabled_modules']);
        }

        return UserResource::make($user->fresh());
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:255'],
        ]);

        $password = $data['password'] ?? Str::password(16, symbols: false);
        $user->forceFill(['password' => $password])->save();

        // Revoke every active session/token issued before the reset.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        $user->tokens()->delete();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'email' => $user->email,
                'password' => $password,
                'generated' => ! isset($data['password']),
            ],
        ]);
    }

    public function toggleActive(Request $request, User $user): UserResource
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'user' => 'You cannot deactivate your own account.',
            ]);
        }

        $user->forceFill(['is_active' => ! $user->is_active])->save();

        if (! $user->is_active) {
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
            $user->tokens()->delete();
        }

        return UserResource::make($user->fresh());
    }

    public function destroy(Request $request, User $user): Response
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'user' => 'You cannot delete your own account.',
            ]);
        }

        if ($user->isSuperAdmin() && $this->activeSuperAdminCount() <= 1) {
            throw ValidationException::withMessages([
                'user' => 'You cannot delete the last super admin.',
            ]);
        }

        $this->deletions->delete($user);

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function guardLastSuperAdmin(User $user, array $data): void
    {
        $downgradesRole = array_key_exists('role', $data) && $data['role'] !== UserRole::SuperAdmin->value;
        $deactivates = array_key_exists('is_active', $data) && $data['is_active'] === false;

        if ($user->isSuperAdmin() && ($downgradesRole || $deactivates) && $this->activeSuperAdminCount() <= 1) {
            throw ValidationException::withMessages([
                'role' => 'At least one active super admin must remain.',
            ]);
        }
    }

    private function activeSuperAdminCount(): int
    {
        return User::query()
            ->where('role', UserRole::SuperAdmin->value)
            ->where('is_active', true)
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->value ?? 'user',
            'is_active' => (bool) $user->is_active,
            'wallet_points' => (int) $user->wallet_points,
            'current_streak' => (int) $user->current_streak,
            'longest_streak' => (int) $user->longest_streak,
            'accounts_count' => (int) ($user->financial_accounts_count ?? 0),
            'debts_count' => (int) ($user->debts_count ?? 0),
            'tasks_count' => (int) ($user->daily_tasks_count ?? 0),
            'modules' => $user->enabledModules(),
            'guides' => $user->guides()->pluck('status', 'module')->all(),
            'created_at' => $user->created_at?->toISOString(),
        ];
    }
}
