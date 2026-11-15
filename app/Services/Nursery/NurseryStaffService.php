<?php

declare(strict_types=1);

namespace App\Services\Nursery;

use App\Models\Employee;
use App\Models\User;
use App\Support\NurseryAccess;
use App\Support\NurseryPermissionCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class NurseryStaffService
{
    public function __construct(
        private readonly NurseryStaffAccountService $accounts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $permissions
     * @return array{employee: Employee, user: \App\Models\User|null, created: bool, temporary_password: ?string}
     */
    public function create(int $tenantUserId, array $data, array $permissions): array
    {
        $payload = $this->buildPayload($data, $permissions, true);

        return DB::transaction(function () use ($tenantUserId, $payload): array {
            $payload['user_id'] = $tenantUserId;
            $payload['code'] = $this->nextCode();
            $payload['status'] = $payload['status'] ?? 'active';

            $employee = Employee::query()->create($payload);

            return $this->withOptionalLoginAccount($employee);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $permissions
     * @return array{employee: Employee, user: \App\Models\User|null, created: bool, temporary_password: ?string}
     */
    public function update(Employee $employee, int $tenantUserId, array $data, array $permissions): array
    {
        abort_unless((int) $employee->user_id === $tenantUserId, 404);

        return DB::transaction(function () use ($employee, $data, $permissions): array {
            $payload = $this->buildPayload($data, $permissions, false);
            $employee->fill($payload);
            $employee->save();

            return $this->withOptionalLoginAccount($employee->fresh(['attachments']) ?? $employee);
        });
    }

    /**
     * حذف نهائي للموظف، مع إزالة حساب الدخول المرتبط إن كان مخصّصاً له.
     */
    public function delete(Employee $employee, int $tenantUserId): void
    {
        if ((int) $employee->user_id !== $tenantUserId) {
            throw new InvalidArgumentException('الموظف غير تابع لهذه الحضانة.');
        }

        DB::transaction(function () use ($employee, $tenantUserId): void {
            $linkedUserId = $employee->linked_user_id ? (int) $employee->linked_user_id : null;

            $employee->delete();

            if ($linkedUserId === null || $linkedUserId === $tenantUserId) {
                return;
            }

            $stillLinked = Employee::withoutGlobalScopes()
                ->where('linked_user_id', $linkedUserId)
                ->exists();

            if ($stillLinked) {
                return;
            }

            $user = User::query()->find($linkedUserId);
            if ($user === null) {
                return;
            }

            if (in_array((string) $user->role, ['admin', 'super_admin'], true)) {
                return;
            }

            if ((string) $user->role === 'supervisor') {
                $user->delete();
            }
        });
    }

    /**
     * @return array{employee: Employee, user: \App\Models\User|null, created: bool, temporary_password: ?string}
     */
    private function withOptionalLoginAccount(Employee $employee): array
    {
        $email = strtolower(trim((string) $employee->email));
        $permissions = NurseryPermissionCatalog::normalize($employee->nursery_permissions);
        $wantsLogin = in_array('login.app', $permissions, true)
            || in_array('login.portal', $permissions, true);

        // لا ننشئ حساب دخول تلقائياً لمجرد وجود بريد — فقط عند صلاحية الدخول أو ربط سابق.
        if (! $wantsLogin && blank($employee->linked_user_id)) {
            return [
                'employee' => $employee,
                'user' => null,
                'created' => false,
                'temporary_password' => null,
            ];
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            if ($wantsLogin) {
                throw new InvalidArgumentException('البريد الإلكتروني مطلوب عند تفعيل صلاحية الدخول.');
            }

            return [
                'employee' => $employee,
                'user' => null,
                'created' => false,
                'temporary_password' => null,
            ];
        }

        $account = $this->accounts->ensureLoginUser($employee);

        return [
            'employee' => $employee->fresh(['attachments']) ?? $employee,
            'user' => $account['user'],
            'created' => $account['created'],
            'temporary_password' => $account['temporary_password'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function buildPayload(array $data, array $permissions, bool $fillRoleTemplateWhenEmpty): array
    {
        $first = trim((string) ($data['first_name'] ?? ''));
        $last = trim((string) ($data['last_name'] ?? ''));
        $name = trim($first.' '.$last);

        if ($name === '') {
            throw new InvalidArgumentException('الاسم الأول واسم العائلة مطلوبان.');
        }

        $email = trim((string) ($data['email'] ?? ''));
        $email = $email !== '' ? strtolower($email) : null;

        $mobile = trim((string) ($data['mobile'] ?? ''));
        if ($mobile === '') {
            throw new InvalidArgumentException('رقم الجوال مطلوب.');
        }

        $systemRole = (string) ($data['nursery_role'] ?? '');
        if (! in_array($systemRole, ['', NurseryAccess::ROLE_RECEPTION, NurseryAccess::ROLE_TEACHER], true)) {
            $systemRole = '';
        }

        if ($fillRoleTemplateWhenEmpty && $permissions === [] && $systemRole !== '') {
            $permissions = NurseryPermissionCatalog::templateForRole($systemRole);
        }

        $needsLogin = in_array('login.app', $permissions, true)
            || in_array('login.portal', $permissions, true);

        if ($needsLogin && ($email === null || $email === '')) {
            throw new InvalidArgumentException('البريد الإلكتروني مطلوب عند تفعيل صلاحية الدخول.');
        }

        return [
            'first_name' => $first,
            'last_name' => $last,
            'name' => $name,
            'id_number' => $data['id_number'] ?? null,
            'gender' => $data['gender'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
            'email' => $email,
            'mobile' => $mobile,
            'phone' => $mobile,
            'address' => $data['address'] ?? null,
            'region' => $data['region'] ?? null,
            'city' => $data['city'] ?? null,
            'nursery_job_role' => $data['nursery_job_role'] ?? null,
            'nursery_education' => $data['nursery_education'] ?? null,
            'nursery_specialization' => $data['nursery_specialization'] ?? null,
            'nursery_role' => $systemRole !== '' ? $systemRole : null,
            'nursery_permissions' => $permissions,
            'nursery_shift_id' => ! empty($data['nursery_shift_id']) ? (int) $data['nursery_shift_id'] : null,
            'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
        ];
    }

    /**
     * يولّد كوداً غير مستخدم عالمياً — اللايف ما زال فيه unique على code لكل الجدول.
     */
    private function nextCode(): string
    {
        $codes = Employee::withoutGlobalScopes()
            ->where('code', 'like', 'EMP-%')
            ->pluck('code');

        $max = 0;
        foreach ($codes as $code) {
            if (preg_match('/^EMP-(\d+)$/i', (string) $code, $match) === 1) {
                $max = max($max, (int) $match[1]);
            }
        }

        $next = max(1, $max + 1);

        do {
            $code = 'EMP-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
            $exists = Employee::withoutGlobalScopes()->where('code', $code)->exists();
            $next++;
        } while ($exists);

        return $code;
    }
}
