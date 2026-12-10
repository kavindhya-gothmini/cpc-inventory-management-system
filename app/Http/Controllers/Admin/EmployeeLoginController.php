<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmployeeLoginController extends Controller
{
    /**
     * Search the locally synchronized CPC employee master and local employees.
     */
    public function create(Request $request)
    {
        $request->validate([
            'epf_no' => ['nullable', 'regex:/^[0-9]{5}$/'],
        ], [
            'epf_no.regex' => 'Enter a valid five-digit EPF number.',
        ]);

        $employee = null;
        $existingUser = null;
        $sourceEmployee = null;
        $masterLookupAttempted = $request->filled('epf_no');
        $masterLookupError = false;

        if ($masterLookupAttempted) {
            $epf = trim((string) $request->input('epf_no'));

            try {
                $sourceEmployee = $this->findCachedEmployeeByEpf($epf);
            } catch (Throwable $exception) {
                report($exception);
                $masterLookupError = true;
            }

            $employee = Employee::with([
                'branch',
                'department',
                'functionUnit',
            ])
                ->whereIn('epf_no', [$epf, 'EPF' . $epf])
                ->first();

            if (! $employee && $sourceEmployee && $sourceEmployee->local_branch_id) {
                $employee = Employee::create([
                    'epf_no' => $epf,
                    'name' => $sourceEmployee->employee_name ?: $epf,
                    'designation' => $sourceEmployee->designation,
                    'branch_id' => $sourceEmployee->local_branch_id,
                    'department_id' => null,
                    'function_unit_id' => null,
                    'is_active' => (bool) $sourceEmployee->is_available,
                ]);
            } elseif ($employee && $sourceEmployee) {
                $employee->update([
                    'is_active' => (bool) $sourceEmployee->is_available,
                ]);
            }

            if ($employee) {
                $existingUser = $this->findEmployeeUser($employee);
            }
        }

        return view('admin.users.create-employee-login', [
            'employee' => $employee,
            'existingUser' => $existingUser,
            'sourceEmployee' => $sourceEmployee,
            'masterLookupAttempted' => $masterLookupAttempted,
            'masterLookupError' => $masterLookupError,
        ]);
    }

    /**
     * Create an employee login only after the cached master and local
     * employee records have been verified.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'epf_no' => [
                'required',
                'regex:/^[0-9]{5}$/',
            ],
            'branch_verified' => [
                'required',
                'accepted',
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'password' => [
                'required',
                'confirmed',
                Password::min(12)->mixedCase()->numbers()->symbols(),
            ],
        ], [
            'epf_no.regex' =>
                'Enter a valid five-digit EPF number.',
            'branch_verified.accepted' =>
                'Confirm that the local branch was verified before creating the login.',
            'email.unique' =>
                'This email address is already linked to a login account.',
            'password.confirmed' =>
                'The password confirmation does not match.',
        ]);

        try {
            $sourceEmployee = $this->findCachedEmployeeByEpf(
                $validated['epf_no']
            );
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'epf_no' =>
                    'The CPC master employee cache could not be checked. No login was created. Please try again later.',
            ]);
        }

        if (! $sourceEmployee) {
            throw ValidationException::withMessages([
                'epf_no' =>
                    'This EPF was not found as a currently available employee in the CPC master cache. No login was created.',
            ]);
        }

        $user = DB::transaction(function () use ($validated, $sourceEmployee) {
            $employee = Employee::with([
                'branch',
                'department',
            ])
                ->whereIn('epf_no', [
                    $validated['epf_no'],
                    'EPF' . $validated['epf_no'],
                ])
                ->lockForUpdate()
                ->first();

            if (! $employee) {
                if (! $sourceEmployee->local_branch_id) {
                    throw ValidationException::withMessages([
                        'epf_no' =>
                            'The CPC source location is not mapped to a local branch.',
                    ]);
                }

                $employee = Employee::create([
                    'epf_no' => $validated['epf_no'],
                    'name' => $sourceEmployee->employee_name
                        ?: $validated['epf_no'],
                    'designation' => $sourceEmployee->designation,
                    'branch_id' => $sourceEmployee->local_branch_id,
                    'department_id' => null,
                    'function_unit_id' => null,
                    'is_active' => (bool) $sourceEmployee->is_available,
                ]);
            } else {
                $employee->update([
                    'is_active' => (bool) $sourceEmployee->is_available,
                ]);
            }

            if (
                ! $employee->branch_id
                || ! $employee->branch
                || ! $employee->branch->is_active
            ) {
                throw ValidationException::withMessages([
                    'epf_no' =>
                        'The local employee must have a valid active branch before a login can be created.',
                ]);
            }

            if (
                $employee->department_id
                && (
                    ! $employee->department
                    || (int) $employee->department->branch_id
                        !== (int) $employee->branch_id
                )
            ) {
                throw ValidationException::withMessages([
                    'epf_no' =>
                        'The local employee department must belong to the assigned branch.',
                ]);
            }

            if ($this->findEmployeeUser($employee)) {
                throw ValidationException::withMessages([
                    'epf_no' =>
                        'This employee already has a login. Search the EPF again to review the existing account.',
                ]);
            }

            $employee->source_location_id =
                is_numeric($sourceEmployee->source_location_id)
                    ? (int) $sourceEmployee->source_location_id
                    : null;
            $employee->save();

            return User::create([
                'employee_id' => $employee->id,
                'branch_id' => $employee->branch_id,
                'epf_number' => $employee->epf_no,
                'name' => $employee->name,
                'email' => strtolower(trim($validated['email'])),
                'phone' => $employee->phone,
                'role' => 'employee',
                'password' => $validated['password'],
                'is_locked' => false,
                'failed_login_attempts' => 0,
                'locked_at' => null,
            ]);
        });

        return redirect()
            ->route('admin.users.create-employee-login', [
                'epf_no' => $user->epf_number,
            ])
            ->with(
                'success',
                'Employee login account created successfully for '
                . $user->name . '.'
            );
    }

    /**
     * Update the login email and optionally the password
     * for an existing employee account.
     */
    public function update(Request $request)
    {
        $request->validate([
            'epf_no' => ['required', 'regex:/^[0-9]{5}$/'],
        ], [
            'epf_no.regex' => 'Enter a valid five-digit EPF number.',
        ]);

        $employee = Employee::where('epf_no', $request->input('epf_no'))
            ->first();

        if (! $employee) {
            throw ValidationException::withMessages([
                'epf_no' =>
                    'No existing employee was found with this EPF number.',
            ]);
        }

        $existingUser = $this->findEmployeeUser($employee);

        if (! $existingUser) {
            throw ValidationException::withMessages([
                'epf_no' =>
                    'No login account exists for this employee. Use the create-login form instead.',
            ]);
        }

        $validated = $request->validate([
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($existingUser->id),
            ],
            'password' => [
                'nullable',
                'confirmed',
                Password::min(12)->mixedCase()->numbers()->symbols(),
            ],
        ], [
            'email.unique' =>
                'This email address is already used by another account.',
            'password.confirmed' =>
                'The password confirmation does not match.',
        ]);

        DB::transaction(function () use (
            $employee,
            $existingUser,
            $validated
        ) {
            $lockedEmployee = Employee::whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $user = User::whereKey($existingUser->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ($user->employee_id !== null
                    && (int) $user->employee_id !== (int) $lockedEmployee->id)
                || (
                    $user->employee_id === null
                    && $user->epf_number !== $lockedEmployee->epf_no
                )
            ) {
                throw ValidationException::withMessages([
                    'epf_no' =>
                        'The login account association has changed. Search the EPF again and retry.',
                ]);
            }

            $updates = [
                'email' => strtolower(trim($validated['email'])),
            ];

            if (! empty($validated['password'])) {
                $updates['password'] = $validated['password'];
            }

            // Never reset lockout state as part of this update.
            $user->update($updates);
        });

        return redirect()
            ->route('admin.users.create-employee-login', [
                'epf_no' => $employee->epf_no,
            ])
            ->with(
                'success',
                'Login details updated successfully for '
                . $existingUser->name . '.'
            );
    }

    /**
     * Find the login linked by employee ID, or by EPF for
     * older accounts that do not yet have employee_id set.
     */
    private function findEmployeeUser(Employee $employee): ?User
    {
        $linkedUser = User::where('employee_id', $employee->id)->first();

        if ($linkedUser) {
            return $linkedUser;
        }

        return User::where('epf_number', $employee->epf_no)->first();
    }

    /**
     * Find an available employee in the locally synchronized CPC master cache.
     */
    private function findCachedEmployeeByEpf(string $epf): ?object
    {
        return DB::table('cpc_master_employees as e')
            ->leftJoin(
                'cpc_master_designations as d',
                'd.source_designation_id',
                '=',
                'e.source_designation_id'
            )
            ->leftJoin(
                'cpc_master_sub_functions as sf',
                'sf.source_sub_function_id',
                '=',
                'e.source_sub_function_id'
            )
            ->leftJoin(
                'cpc_master_functions as f',
                'f.source_function_id',
                '=',
                'e.source_function_id'
            )
            ->leftJoin(
                'cpc_master_locations as l',
                'l.source_location_id',
                '=',
                'e.source_location_id'
            )
            ->whereIn('e.source_epf_no', [$epf, 'EPF' . $epf])
            ->where('e.is_available', true)
            ->select([
                'e.source_epf_no as epf_no',
                DB::raw(
                    "COALESCE(NULLIF(TRIM(e.full_name), ''), "
                    . "NULLIF(TRIM(e.name_with_initials), '')) "
                    . 'as employee_name'
                ),
                'd.designation_name as designation',
                'sf.sub_function_name as sub_function',
                'f.function_name',
                'e.source_location_id',
                'l.location_name as source_location_name',
                'l.local_branch_id',
            ])
            ->first();
    }
}
