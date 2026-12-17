<?php

namespace App\Services;

use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BulkUserImportService
{
    private const HEADER_MAP = [
        'employee_no' => ['employeeno', 'empno', 'employeeid', 'empid', 'employeenumber', 'empnumber', 'staffid', 'staffno'],
        'name' => ['name', 'fullname', 'employeename', 'empname', 'username'],
        'email' => ['email', 'emailid', 'emailaddress', 'mail'],
        'password' => ['password', 'defaultpassword', 'initialpassword', 'pass'],
    ];

    public function __construct(private ErpWorkbook $workbook)
    {
    }

    /**
     * Parse and normalize a header row into column index map.
     *
     * @param  array<int, mixed>  $headerRow
     * @return array<string, int>
     */
    public static function mapHeaders(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $index => $raw) {
            $normalized = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '', (string) $raw));
            if ($normalized === '') {
                continue;
            }
            foreach (self::HEADER_MAP as $field => $aliases) {
                if (! isset($map[$field]) && in_array($normalized, $aliases, true)) {
                    $map[$field] = (int) $index;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * Generate a cryptographically random temporary password that satisfies strict policy rules.
     */
    public static function generateSecurePassword(int $length = 14): string
    {
        $length = max(12, $length);
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!@#$%&*-_+=';
        $all = $upper.$lower.$digits.$symbols;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
        ];

        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Fisher-Yates shuffle with CSPRNG
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Parse, validate, and import users from CSV/XLSX/XLS.
     * Never stores or logs plaintext passwords.
     *
     * @return array{created: int, skipped: int, skipped_rows: list<array{row: int, employee_no: string, reason: string}>, profile_name: string, generated_credentials: list<array{employee_no: string, name: string, email: string, password: string}>}
     */
    public function import(UploadedFile $file, ?string $defaultPassword, ?AccessProfile $profile, User $actor, bool $mustChangePassword = false, bool $generateUniquePasswords = false): array
    {
        $rows = $this->workbook->rows($file);
        if (empty($rows)) {
            throw new \RuntimeException('The uploaded file is empty.');
        }

        $headerRow = array_shift($rows);
        $columns = self::mapHeaders($headerRow);
        if (! isset($columns['employee_no'])) {
            throw new \RuntimeException('Missing required column: employee_no (accepted headers: employee_no, emp_no, employee_id, emp_id, staff_id).');
        }

        $existingEmpNos = User::whereNotNull('employee_no')
            ->pluck('employee_no')
            ->mapWithKeys(fn ($v) => [strtolower(trim((string) $v)) => true])
            ->all();

        $existingEmails = User::whereNotNull('email')
            ->pluck('email')
            ->mapWithKeys(fn ($v) => [strtolower(trim((string) $v)) => true])
            ->all();

        $seenEmpNos = [];
        $seenEmails = [];
        $toCreate = [];
        $skippedRows = [];
        $generatedCredentials = [];

        if ($generateUniquePasswords) {
            $mustChangePassword = true;
        }

        foreach ($rows as $offset => $row) {
            $rowNumber = $offset + 2; // 1-based including header row
            $isBlank = empty(array_filter($row, fn ($v) => trim((string) ($v ?? '')) !== ''));
            if ($isBlank) {
                continue;
            }

            $employeeNo = trim((string) ($row[$columns['employee_no']] ?? ''));
            $name = isset($columns['name']) ? trim((string) ($row[$columns['name']] ?? '')) : '';
            $email = isset($columns['email']) ? Str::lower(trim((string) ($row[$columns['email']] ?? ''))) : '';
            $rowPassword = isset($columns['password']) ? trim((string) ($row[$columns['password']] ?? '')) : '';

            if ($employeeNo === '') {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => '', 'reason' => 'Employee number is blank.'];
                continue;
            }

            if (strlen($employeeNo) > 50 || ! preg_match('/^[A-Za-z0-9_.\-\/]+$/', $employeeNo)) {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Invalid employee number format (use letters, digits, _, -, ., / only; max 50 chars).'];
                continue;
            }

            $empKey = strtolower($employeeNo);
            if (isset($existingEmpNos[$empKey])) {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Employee number already exists.'];
                continue;
            }
            if (isset($seenEmpNos[$empKey])) {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Duplicate employee number in uploaded file.'];
                continue;
            }

            if ($email !== '') {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                    $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Invalid email address.'];
                    continue;
                }
                if (isset($existingEmails[$email])) {
                    $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Email already exists.'];
                    continue;
                }
                if (isset($seenEmails[$email])) {
                    $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Duplicate email in uploaded file.'];
                    continue;
                }
            }

            $generated = false;
            if ($rowPassword !== '') {
                $effectivePassword = $rowPassword;
            } elseif ($generateUniquePasswords) {
                $effectivePassword = self::generateSecurePassword(14);
                $generated = true;
            } else {
                $effectivePassword = (string) ($defaultPassword ?? '');
            }

            if ($rowPassword !== '') {
                $pwdCheck = \Illuminate\Support\Facades\Validator::make(
                    ['password' => $effectivePassword],
                    ['password' => [\Illuminate\Validation\Rules\Password::defaults()]]
                );
                if ($pwdCheck->fails()) {
                    $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => $pwdCheck->errors()->first('password')];
                    continue;
                }
            } elseif (strlen($effectivePassword) < 10) {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => 'Password must be at least 10 characters.'];
                continue;
            }

            $seenEmpNos[$empKey] = true;
            if ($email !== '') {
                $seenEmails[$email] = true;
            }

            $resolvedName = $name !== '' ? Str::limit($name, 255, '') : 'Employee '.$employeeNo;
            $toCreate[] = [
                'employee_no' => $employeeNo,
                'name' => $resolvedName,
                'email' => $email !== '' ? $email : null,
                'password' => $effectivePassword,
                'role' => $profile ? $profile->base_role : 'VIEWER',
                'is_active' => true,
            ];

            if ($generated) {
                $generatedCredentials[] = [
                    'employee_no' => $employeeNo,
                    'name' => $resolvedName,
                    'email' => $email,
                    'password' => $effectivePassword,
                ];
            }
        }

        $createdCount = 0;
        DB::transaction(function () use ($toCreate, $profile, $actor, $file, $mustChangePassword, $generateUniquePasswords, &$createdCount, $skippedRows) {
            foreach ($toCreate as $attributes) {
                $user = User::create($attributes);
                if ($profile) {
                    $profile->applyToUser($user);
                }
                if ($mustChangePassword) {
                    $user->forceFill(['must_change_password' => true])->save();
                }
                $createdCount++;
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'users_bulk_imported',
                'entity_type' => 'User',
                'entity_id' => null,
                'metadata' => [
                    'filename' => basename($file->getClientOriginalName()),
                    'created_count' => $createdCount,
                    'skipped_count' => count($skippedRows),
                    'access_profile_id' => $profile?->id,
                    'access_profile_name' => $profile?->name ?? 'VIEWER role default',
                    'must_change_password' => $mustChangePassword,
                    'unique_passwords_generated' => $generateUniquePasswords,
                ],
                'ip_address' => request()?->ip(),
            ]);
        });

        return [
            'created' => $createdCount,
            'skipped' => count($skippedRows),
            'skipped_rows' => $skippedRows,
            'profile_name' => $profile?->name ?? 'VIEWER role default',
            'generated_credentials' => $generatedCredentials,
        ];
    }
}
