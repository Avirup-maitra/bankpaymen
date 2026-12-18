<?php

namespace App\Services;

use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class BulkUserImportService
{
    private const HEADER_MAP = [
        'employee_no' => ['employeeno', 'empno', 'employeeid', 'empid', 'employeenumber', 'empnumber', 'staffid', 'staffno', 'empcode', 'employeecode'],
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
     * Find the header row (scanning up to the first 15 rows to tolerate title/blank rows).
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @return array{index: int, columns: array<string, int>}|null
     */
    public static function locateHeader(array $rows): ?array
    {
        foreach (array_slice($rows, 0, 15, true) as $idx => $row) {
            $cols = self::mapHeaders($row);
            if (isset($cols['employee_no'])) {
                return ['index' => (int) $idx, 'columns' => $cols];
            }
        }

        return null;
    }

    /**
     * Convert Excel numeric employee numbers without `.0` or scientific notation.
     */
    public static function normalizeEmployeeNo(mixed $raw): string
    {
        if (is_int($raw)) {
            return (string) $raw;
        }
        if (is_float($raw) && is_finite($raw) && floor($raw) === $raw && abs($raw) < 1e15) {
            return number_format($raw, 0, '', '');
        }

        $str = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) ($raw ?? '')));
        if (preg_match('/^([0-9]+)\.0+$/', $str, $m)) {
            return $m[1];
        }

        return $str;
    }

    /**
     * Parse, validate, and import users from CSV/XLSX/XLS.
     * Never stores or logs plaintext passwords.
     *
     * @return array{created: int, skipped: int, skipped_rows: list<array{row: int, employee_no: string, reason: string}>, profile_name: string, generated_credentials: list<array{employee_no: string, name: string, email: string, password: string}>}
     */
    public function import(UploadedFile $file, ?string $defaultPassword, ?AccessProfile $profile, User $actor, bool $mustChangePassword = false, bool $generateUniquePasswords = false): array
    {
        @set_time_limit(180);

        $rows = $this->workbook->rows($file);
        if (empty($rows)) {
            throw new \RuntimeException('The uploaded file is empty.');
        }

        $located = self::locateHeader($rows);
        if (! $located) {
            throw new \RuntimeException('Missing required column: employee_no (accepted headers: employee_no, emp_no, employee_id, emp_id, staff_id).');
        }
        $headerIdx = $located['index'];
        $columns = $located['columns'];
        $dataRows = array_slice($rows, $headerIdx + 1, null, true);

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

        foreach ($dataRows as $originalIdx => $row) {
            $rowNumber = ((int) $originalIdx) + 1; // 1-based Excel row number
            $isBlank = empty(array_filter($row, fn ($v) => trim((string) ($v ?? '')) !== ''));
            if ($isBlank) {
                continue;
            }

            $employeeNo = self::normalizeEmployeeNo($row[$columns['employee_no']] ?? '');
            $name = isset($columns['name']) ? trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) ($row[$columns['name']] ?? ''))) : '';
            $email = isset($columns['email']) ? Str::lower(trim(preg_replace('/[\s\x{00A0}]+/u', '', (string) ($row[$columns['email']] ?? '')))) : '';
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

            $pwCheck = Validator::make(['password' => $effectivePassword], ['password' => ['required', 'string', Password::defaults()]]);
            if ($pwCheck->fails()) {
                $skippedRows[] = ['row' => $rowNumber, 'employee_no' => $employeeNo, 'reason' => $pwCheck->errors()->first('password')];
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
