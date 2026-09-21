<?php

namespace App\Services;

use App\Enums\RoleEnum;
use App\Http\Resources\UserResource;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\StudentProgress;
use App\Models\User;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use Spatie\Permission\Models\Role;
use Throwable;

class UserCsvImportService
{
    private const MAX_ROWS = 500;

    private const REQUIRED_HEADERS = ['name', 'email', 'role'];

    public function __construct(
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * Identity is the normalized email (trim + lowercase). Existing emails are updated (status, role, password, scope).
     *
     * @return array{
     *     status: string,
     *     total_rows: int,
     *     imported_count: int,
     *     updated_count: int,
     *     skipped_count: int,
     *     failed_count: int,
     *     duplicate_count: int,
     *     items: array<int, array<string, mixed>>,
     *     errors: list<array{row: int, email: string, message: string}>,
     *     results: list<array{row: int, email: string, status: string, message: string|null}>
     * }
     */
    public function import(UploadedFile $file, User $actor, ?string $defaultPassword = null): array
    {
        if ($defaultPassword !== null) {
            $passwordError = $this->passwordError($defaultPassword);
            if ($passwordError) {
                throw ValidationException::withMessages([
                    'password' => $passwordError,
                ]);
            }
        }

        $rows = $this->parse($file);
        $created = [];
        $errors = [];
        $results = [];
        $seenEmails = [];
        $imported = 0;
        $updated = 0;
        $failed = 0;
        $duplicates = 0;

        $totalRows = count($rows);

        foreach ($rows as $entry) {
            $line = $entry['line'];
            $row = $entry['data'];
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $name = trim((string) ($row['name'] ?? $row['full_name'] ?? ''));
            $roleRaw = trim((string) ($row['role'] ?? ''));
            $statusRaw = trim((string) ($row['status'] ?? ''));
            $passwordRaw = trim((string) ($row['password'] ?? ''));

            if (
                $email === ''
                && $name === ''
                && $roleRaw === ''
                && $statusRaw === ''
                && $passwordRaw === ''
                && $this->scopeRaw($row) === ''
                && $this->diplomaRaw($row) === ''
            ) {
                continue;
            }

            $fail = function (string $message, array $meta = []) use ($line, $email, &$errors, &$results, &$failed): void {
                $failed++;
                $errors[] = ['row' => $line, 'email' => $email, 'message' => $message];
                $results[] = $this->resultRow($line, $email, 'failed', $message, $meta);
            };

            $skip = function (string $message, array $meta = []) use ($line, $email, &$errors, &$results, &$duplicates): void {
                $duplicates++;
                $errors[] = ['row' => $line, 'email' => $email, 'message' => $message];
                $results[] = $this->resultRow($line, $email, 'skipped', $message, $meta);
            };

            if ($name === '' || strlen($name) < 3) {
                $fail('Name is required (min 3 characters).');
                continue;
            }

            if (strlen($name) > 255) {
                $fail('Name must be 255 characters or less.');
                continue;
            }

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $fail('A valid email is required.');
                continue;
            }

            if (isset($seenEmails[$email])) {
                $skip('Duplicate email in this CSV. User identity is the normalized email.');
                continue;
            }

            $role = $this->resolveRole($roleRaw);
            if ($roleRaw === '' || $role === null) {
                $fail('Role is required and must be a supported Mastery role.');
                continue;
            }

            if (
                $role === RoleEnum::SYSTEM_ADMINISTRATOR->value
                && ! $actor->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
            ) {
                $fail('Only a System Administrator can create that role.');
                continue;
            }

            $status = $this->resolveStatus($statusRaw);
            if ($status === null) {
                $fail('Status must be active or inactive.');
                continue;
            }

            $password = $passwordRaw !== '' ? $passwordRaw : $defaultPassword;
            if ($password !== null && $password !== '') {
                $passwordError = $this->passwordError($password);
                if ($passwordError) {
                    $fail($passwordError);
                    continue;
                }
            } else {
                $password = null;
            }

            $scope = $this->resolveAcademicScope($role, $row);
            if ($scope['error']) {
                $fail($scope['error'], $this->scopeResultMeta($role, $status, $scope));
                continue;
            }

            $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            if (
                $existing
                && $existing->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
                && ! $actor->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
            ) {
                $fail('Only a System Administrator can update that user.', $this->scopeResultMeta($role, $status, $scope));
                continue;
            }

            $isUpdate = $existing !== null;

            try {
                $user = DB::transaction(function () use ($existing, $name, $email, $role, $status, $password, $scope) {
                    if ($existing) {
                        $existing->name = $name;
                        $existing->status = $status;
                        if ($password !== null) {
                            $existing->password = $password;
                        }
                        $existing->save();
                        $user = $existing;
                    } else {
                        $user = User::query()->create([
                            'name' => $name,
                            'email' => $email,
                            'password' => $password ?? Str::password(12),
                            'status' => $status,
                        ]);
                    }

                    Role::findOrCreate($role, 'api');
                    $user->syncRoles([$role]);
                    if ($user->hasRole(RoleEnum::STUDENT->value)) {
                        $user->ensureStudentProfile();
                    }

                    if ($scope['group'] && $scope['diploma']) {
                        $this->assignScope($user, $scope['diploma'], $scope['group']);
                    }

                    return $user->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group']);
                });
            } catch (QueryException $exception) {
                if ($this->isUsersEmailUniqueViolation($exception)) {
                    $skip('Email is already registered. Existing users are not updated.');
                    continue;
                }

                Log::error('User CSV import row failed', [
                    'row' => $line,
                    'email' => $email,
                    'exception' => $exception,
                ]);
                $fail('Unexpected error while saving this user.');
                continue;
            } catch (Throwable $exception) {
                Log::error('User CSV import row failed', [
                    'row' => $line,
                    'email' => $email,
                    'exception' => $exception,
                ]);
                $fail('Unexpected error while saving this user.');
                continue;
            }

            $seenEmails[$email] = true;

            if (! $isUpdate) {
                try {
                    $this->notifications->send($user, 'announcement', 'Your account is ready', 'An administrator imported your Mastery account.', 'profile');
                } catch (Throwable $exception) {
                    Log::error('User CSV import notification failed', [
                        'row' => $line,
                        'email' => $email,
                        'user_id' => $user->id,
                        'exception' => $exception,
                    ]);
                }
            }

            $created[] = UserResource::make($user)->resolve();
            $meta = $this->scopeResultMeta($role, $status, $scope);
            if ($isUpdate) {
                $updated++;
                $results[] = $this->resultRow($line, $email, 'updated', 'Existing user was updated.', $meta);
            } else {
                $imported++;
                $results[] = $this->resultRow($line, $email, 'imported', 'created Successfully', $meta);
            }
        }

        $status = $totalRows === 0
            ? 'failed'
            : ($failed === 0 && $duplicates === 0 ? 'completed' : 'completed_with_errors');

        return [
            'status' => $status,
            'total_rows' => $totalRows,
            'imported_count' => $imported,
            'updated_count' => $updated,
            'skipped_count' => $duplicates,
            'failed_count' => $failed,
            'duplicate_count' => $duplicates,
            'items' => $created,
            'errors' => $errors,
            'results' => $results,
        ];
    }

    /**
     * @return list<array{line: int, data: array<string, string>}>
     */
    private function parse(UploadedFile $file): array
    {
        if ($file->getSize() <= 0) {
            throw ValidationException::withMessages([
                'file' => 'The import file is empty.',
            ]);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        if ($extension === 'xlsx') {
            try {
                return $this->rowsFromRecords($this->readXlsxRecords($file), true);
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                Log::error('User Excel import parse failed', ['exception' => $exception]);

                throw ValidationException::withMessages([
                    'file' => 'The Excel file could not be read.',
                ]);
            }
        }

        return $this->rowsFromRecords($this->readCsvRecords($file), false);
    }

    /**
     * @return list<array{line: int, values: list<string>}>
     */
    private function readCsvRecords(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file could not be read.',
            ]);
        }

        $records = [];
        $physicalLine = 0;
        while (($values = fgetcsv($handle)) !== false) {
            $physicalLine++;
            if ($physicalLine === 1 && is_array($values) && isset($values[0])) {
                $values[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $values[0]) ?? $values[0];
            }
            if ($physicalLine > 1 && $this->isEmptyCsvRecord($values ?: [])) {
                continue;
            }
            $records[] = [
                'line' => $physicalLine,
                'values' => array_map(fn ($item) => trim((string) $item), $values ?: []),
            ];
        }

        fclose($handle);

        return $records;
    }

    /**
     * @return list<array{line: int, values: list<string>}>
     */
    private function readXlsxRecords(UploadedFile $file): array
    {
        $archive = (string) file_get_contents((string) $file->getRealPath());
        $sharedStrings = $this->xlsxSharedStrings($archive);
        $sheetXml = $this->xlsxWorksheetXml($archive);

        if ($sheetXml === '') {
            throw ValidationException::withMessages([
                'file' => 'The Excel file has no worksheet data.',
            ]);
        }

        $sheet = $this->xlsxSimpleXml($sheetXml);
        $sheetData = $this->xlsxChild($sheet, 'sheetData');
        if (! $sheetData instanceof SimpleXMLElement) {
            throw ValidationException::withMessages([
                'file' => 'The Excel file has no worksheet data.',
            ]);
        }

        $records = [];
        $isHeader = true;
        foreach ($this->xlsxChildren($sheetData, 'row') as $xmlRow) {
            $line = (int) ((string) $xmlRow['r'] ?: 0);
            $values = $this->xlsxRowValues($xmlRow, $sharedStrings);
            if (! $isHeader && $this->isEmptyCsvRecord($values)) {
                continue;
            }
            if ($line < 1) {
                $line = count($records) + 1;
            }
            $records[] = ['line' => $line, 'values' => $values];
            $isHeader = false;
        }

        return $records;
    }

    /**
     * @param  list<array{line: int, values: list<string>}>  $records
     * @return list<array{line: int, data: array<string, string>}>
     */
    private function rowsFromRecords(array $records, bool $padShortRows): array
    {
        if ($records === []) {
            throw ValidationException::withMessages([
                'file' => 'The import file is missing a header row.',
            ]);
        }

        $headerRecord = array_shift($records);
        $headers = array_map(fn ($item) => strtolower(trim((string) $item)), $headerRecord['values']);
        while ($headers !== [] && end($headers) === '') {
            array_pop($headers);
        }
        $headers = array_values($headers);

        if ($headers === [] || in_array('', $headers, true)) {
            throw ValidationException::withMessages([
                'file' => 'The import file is missing a header row.',
            ]);
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw ValidationException::withMessages([
                'file' => 'Duplicate CSV headers are not allowed.',
            ]);
        }

        $hasName = in_array('name', $headers, true) || in_array('full_name', $headers, true);
        $missing = [];
        if (! $hasName) {
            $missing[] = 'name';
        }
        foreach (['email', 'role'] as $required) {
            if (! in_array($required, $headers, true)) {
                $missing[] = $required;
            }
        }
        if ($missing) {
            throw ValidationException::withMessages([
                'file' => 'The CSV is missing required headers: '.implode(', ', $missing).'.',
            ]);
        }

        $headerCount = count($headers);
        $rows = [];
        foreach ($records as $record) {
            $line = $record['line'];
            $values = $record['values'];
            while ($padShortRows && count($values) > $headerCount && trim((string) end($values)) === '') {
                array_pop($values);
            }
            if ($padShortRows && count($values) < $headerCount) {
                $values = array_pad($values, $headerCount, '');
            }
            if ($this->isEmptyCsvRecord($values)) {
                continue;
            }
            if (count($values) !== $headerCount) {
                throw ValidationException::withMessages([
                    'file' => 'The CSV structure is invalid. Row '.$line.' must have exactly '.$headerCount.' columns.',
                ]);
            }

            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = trim((string) $values[$index]);
            }
            $rows[] = ['line' => $line, 'data' => $row];
            if (count($rows) > self::MAX_ROWS) {
                throw ValidationException::withMessages([
                    'file' => 'CSV cannot contain more than '.self::MAX_ROWS.' data rows.',
                ]);
            }
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => 'The import file has no data rows.',
            ]);
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function xlsxSharedStrings(string $archive): array
    {
        $xml = $this->zipEntryContents($archive, 'xl/sharedStrings.xml');
        if ($xml === '') {
            return [];
        }

        $sst = $this->xlsxSimpleXml($xml);
        $items = [];
        foreach ($this->xlsxChildren($sst, 'si') as $si) {
            $items[] = $this->xlsxText($si);
        }

        return $items;
    }

    private function xlsxWorksheetXml(string $archive): string
    {
        $sheet = $this->zipEntryContents($archive, 'xl/worksheets/sheet1.xml');
        if ($sheet !== '') {
            return $sheet;
        }

        foreach ($this->zipEntryNames($archive) as $name) {
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) === 1) {
                return $this->zipEntryContents($archive, $name);
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function zipEntryNames(string $archive): array
    {
        return array_keys($this->zipCentralDirectory($archive));
    }

    private function zipEntryContents(string $archive, string $name): string
    {
        $entries = $this->zipCentralDirectory($archive);
        if (! isset($entries[$name])) {
            return '';
        }

        $entry = $entries[$name];
        $localOffset = $entry['offset'];
        if (substr($archive, $localOffset, 4) !== "PK\x03\x04") {
            return '';
        }

        $nameLength = unpack('v', substr($archive, $localOffset + 26, 2))[1] ?? 0;
        $extraLength = unpack('v', substr($archive, $localOffset + 28, 2))[1] ?? 0;
        $dataOffset = $localOffset + 30 + $nameLength + $extraLength;
        $compressed = substr($archive, $dataOffset, $entry['size']);

        if ($entry['method'] === 0) {
            return $compressed;
        }

        if ($entry['method'] === 8) {
            $inflated = @gzinflate($compressed);

            return is_string($inflated) ? $inflated : '';
        }

        return '';
    }

    /**
     * @return array<string, array{offset: int, size: int, method: int}>
     */
    private function zipCentralDirectory(string $archive): array
    {
        $eocd = strrpos($archive, "PK\x05\x06");
        if ($eocd === false) {
            throw ValidationException::withMessages([
                'file' => 'The Excel file could not be read.',
            ]);
        }

        $cdOffset = unpack('V', substr($archive, $eocd + 16, 4))[1] ?? 0;
        $cdSize = unpack('V', substr($archive, $eocd + 12, 4))[1] ?? 0;
        $position = $cdOffset;
        $end = $cdOffset + $cdSize;
        $entries = [];

        while ($position + 46 <= $end && substr($archive, $position, 4) === "PK\x01\x02") {
            $method = unpack('v', substr($archive, $position + 10, 2))[1] ?? 0;
            $size = unpack('V', substr($archive, $position + 20, 4))[1] ?? 0;
            $nameLength = unpack('v', substr($archive, $position + 28, 2))[1] ?? 0;
            $extraLength = unpack('v', substr($archive, $position + 30, 2))[1] ?? 0;
            $commentLength = unpack('v', substr($archive, $position + 32, 2))[1] ?? 0;
            $offset = unpack('V', substr($archive, $position + 42, 4))[1] ?? 0;
            $name = substr($archive, $position + 46, $nameLength);
            $entries[$name] = [
                'offset' => $offset,
                'size' => $size,
                'method' => $method,
            ];
            $position += 46 + $nameLength + $extraLength + $commentLength;
        }

        return $entries;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<string>
     */
    private function xlsxRowValues(SimpleXMLElement $xmlRow, array $sharedStrings): array
    {
        $byIndex = [];
        $maxIndex = -1;
        foreach ($this->xlsxChildren($xmlRow, 'c') as $cell) {
            $ref = strtoupper((string) $cell['r']);
            $index = $this->xlsxColumnIndex($ref);
            $maxIndex = max($maxIndex, $index);
            $byIndex[$index] = $this->xlsxCellValue($cell, $sharedStrings);
        }

        $values = [];
        for ($index = 0; $index <= $maxIndex; $index++) {
            $values[] = $byIndex[$index] ?? '';
        }

        return $values;
    }

    /**
     * @param  list<string>  $sharedStrings
     */
    private function xlsxCellValue(SimpleXMLElement $cell, array $sharedStrings): string
    {
        $type = (string) $cell['t'];
        $valueNode = $this->xlsxChild($cell, 'v');
        $raw = $valueNode instanceof SimpleXMLElement ? (string) $valueNode : '';

        if ($type === 's') {
            return trim((string) ($sharedStrings[(int) $raw] ?? ''));
        }
        if ($type === 'inlineStr') {
            return trim($this->xlsxText($cell));
        }

        return trim($raw);
    }

    private function xlsxNs(SimpleXMLElement $xml): string
    {
        $namespaces = $xml->getDocNamespaces(true) ?: $xml->getNamespaces(true);

        return $namespaces['']
            ?? $namespaces['main']
            ?? 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private function xlsxChildren(SimpleXMLElement $xml, string $name): array
    {
        $nodes = [];
        foreach ($xml->children($this->xlsxNs($xml)) as $childName => $child) {
            if ($childName === $name) {
                $nodes[] = $child;
            }
        }
        if ($nodes !== []) {
            return $nodes;
        }

        foreach ($xml->children() as $childName => $child) {
            if ($childName === $name) {
                $nodes[] = $child;
            }
        }

        return $nodes;
    }

    private function xlsxChild(SimpleXMLElement $xml, string $name): ?SimpleXMLElement
    {
        return $this->xlsxChildren($xml, $name)[0] ?? null;
    }

    private function xlsxText(SimpleXMLElement $xml): string
    {
        $parts = [];
        $this->xlsxCollectText($xml, $parts);

        return implode('', $parts);
    }

    /**
     * @param  list<string>  $parts
     */
    private function xlsxCollectText(SimpleXMLElement $xml, array &$parts): void
    {
        foreach ([$this->xlsxNs($xml), null] as $namespace) {
            $children = $namespace === null ? $xml->children() : $xml->children($namespace);
            foreach ($children as $name => $child) {
                if ($name === 't') {
                    $parts[] = (string) $child;
                    continue;
                }
                $this->xlsxCollectText($child, $parts);
            }
            if ($parts !== []) {
                return;
            }
        }
    }

    private function xlsxColumnIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)/', $cellRef, $matches) !== 1) {
            return 0;
        }

        $index = 0;
        foreach (str_split($matches[1]) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    private function xlsxSimpleXml(string $xml): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $element = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_use_internal_errors($previous);
        }

        if (! $element instanceof SimpleXMLElement) {
            throw ValidationException::withMessages([
                'file' => 'The Excel file could not be read.',
            ]);
        }

        return $element;
    }

    private function isEmptyCsvRecord(array $values): bool
    {
        if ($values === [null] || $values === false) {
            return true;
        }

        foreach ($values as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function resolveRole(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === '') {
            return null;
        }

        $map = [
            'student' => RoleEnum::STUDENT->value,
            'students' => RoleEnum::STUDENT->value,
            'instructor' => RoleEnum::INSTRUCTOR->value,
            'content reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'content_reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'content-reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'academic administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'academic_administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'academic-administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'academic' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'system administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
            'system_administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
            'system-administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
            'admin' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ];

        return $map[$value] ?? (in_array($raw, RoleEnum::values(), true) ? $raw : null);
    }

    private function resolveStatus(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === '' || in_array($value, ['active', 'enabled', '1'], true)) {
            return 'active';
        }
        if (in_array($value, ['inactive', 'disabled', '0'], true)) {
            return 'inactive';
        }

        return null;
    }

    private function resultRow(int $line, string $email, string $status, ?string $message, array $meta = []): array
    {
        $role = (string) ($meta['role'] ?? '');
        $accountStatus = (string) ($meta['account_status'] ?? '');

        return [
            'row' => $line,
            'email' => $email,
            'status' => $status,
            'message' => $message,
            'role' => $role !== '' ? $role : '-',
            'account_status' => $accountStatus !== '' ? $accountStatus : '-',
            'diploma' => (string) ($meta['diploma'] ?? '-'),
            'academic_scope' => (string) ($meta['academic_scope'] ?? '-'),
            'processed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{error: string|null, group: ?Group, diploma: ?AcademicNode}  $scope
     * @return array{role: string, account_status: string, diploma: string, academic_scope: string}
     */
    private function scopeResultMeta(string $role, string $status, array $scope): array
    {
        $accountStatus = $status === 'active' ? 'active' : 'not active';
        $scopedRoles = [RoleEnum::STUDENT->value, RoleEnum::INSTRUCTOR->value];
        if (! in_array($role, $scopedRoles, true)) {
            return [
                'role' => $role,
                'account_status' => $accountStatus,
                'diploma' => '-',
                'academic_scope' => '-',
            ];
        }

        return [
            'role' => $role,
            'account_status' => $accountStatus,
            'diploma' => $scope['diploma']?->title ?: '-',
            'academic_scope' => $scope['group']?->name ?: '-',
        ];
    }

    private function passwordError(string $password): ?string
    {
        $length = strlen($password);
        if ($length < 8 || $length > 15) {
            return 'Password must be 8 to 15 characters.';
        }
        if (
            ! preg_match('/^[\x20-\x7E]+$/', $password)
            || ! preg_match('/[a-z]/', $password)
            || ! preg_match('/[A-Z]/', $password)
            || ! preg_match('/[0-9]/', $password)
            || ! preg_match('/[@$!%*?&#]/', $password)
        ) {
            return 'The password must include uppercase, lowercase, a number, and a special character (@$!%*?&#).';
        }

        return null;
    }

    private function scopeRaw(array $row): string
    {
        return trim((string) (
            $row['academic_scope']
            ?? $row['scope']
            ?? $row['group']
            ?? $row['group_id']
            ?? $row['cohort']
            ?? ''
        ));
    }

    private function diplomaRaw(array $row): string
    {
        return trim((string) ($row['diploma'] ?? $row['diploma_id'] ?? ''));
    }

    /**
     * @return array{error: string|null, group: ?Group, diploma: ?AcademicNode}
     */
    private function resolveAcademicScope(string $role, array $row): array
    {
        $empty = ['error' => null, 'group' => null, 'diploma' => null];
        $groupValue = $this->scopeRaw($row);
        $diplomaValue = $this->diplomaRaw($row);
        $needsScope = in_array($role, [RoleEnum::STUDENT->value, RoleEnum::INSTRUCTOR->value], true);

        if (! $needsScope) {
            return $empty;
        }

        if ($groupValue === '' && $diplomaValue === '') {
            return $empty;
        }

        $declaredDiploma = null;
        if ($diplomaValue !== '') {
            $diplomas = $this->findDiplomas($diplomaValue);
            if ($diplomas->count() === 0) {
                return ['error' => 'Academic scope diploma was not found.', 'group' => null, 'diploma' => null];
            }
            if ($diplomas->count() > 1) {
                return ['error' => 'Ambiguous diploma name. Please use diploma_id.', 'group' => null, 'diploma' => null];
            }
            $declaredDiploma = $diplomas->first();
        }

        $group = null;
        if ($groupValue !== '') {
            $matches = $this->findGroups($groupValue, $declaredDiploma?->id);
            if ($matches->count() === 1) {
                $group = $matches->first();
            } elseif ($matches->count() > 1) {
                return ['error' => 'Ambiguous group name. Please use group_id.', 'group' => null, 'diploma' => null];
            } else {
                $asDiploma = $this->findDiplomas($groupValue);
                if ($asDiploma->count() === 1) {
                    $fromScope = $asDiploma->first();
                    if ($declaredDiploma && (string) $declaredDiploma->id !== (string) $fromScope->id) {
                        return ['error' => 'The selected group does not belong to the selected diploma.', 'group' => null, 'diploma' => null];
                    }
                    $declaredDiploma = $fromScope;
                } else {
                    return ['error' => 'Group not found.', 'group' => null, 'diploma' => null];
                }
            }
        }

        if (! $group && $declaredDiploma) {
            $underDiploma = Group::query()
                ->where('academic_node_id', $declaredDiploma->id)
                ->get()
                ->filter(fn (Group $candidate) => $candidate->isAssignable())
                ->values();
            if ($underDiploma->count() === 1) {
                $group = $underDiploma->first();
            } elseif ($underDiploma->isEmpty()) {
                return ['error' => 'Academic scope group is required when a diploma is provided. Use academic_scope or group as an upcoming or active group name or UUID.', 'group' => null, 'diploma' => null];
            } else {
                return ['error' => 'Ambiguous group name. Please use group_id.', 'group' => null, 'diploma' => null];
            }
        }

        if (! $group) {
            return ['error' => 'Group not found.', 'group' => null, 'diploma' => null];
        }

        if (! $group->academic_node_id) {
            return ['error' => 'Academic scope group is not linked to a diploma.', 'group' => null, 'diploma' => null];
        }

        if (! $group->isAssignable()) {
            return ['error' => 'Only upcoming or active groups can be assigned.', 'group' => null, 'diploma' => null];
        }

        $diploma = AcademicNode::query()
            ->whereKey($group->academic_node_id)
            ->where('level', 'diploma')
            ->first();

        if (! $diploma) {
            return ['error' => 'Academic scope diploma was not found.', 'group' => null, 'diploma' => null];
        }

        if ($declaredDiploma && (string) $declaredDiploma->id !== (string) $diploma->id) {
            return ['error' => 'The selected group does not belong to the selected diploma.', 'group' => null, 'diploma' => null];
        }

        return ['error' => null, 'group' => $group, 'diploma' => $diploma];
    }

    /**
     * @return \Illuminate\Support\Collection<int, Group>
     */
    private function findGroups(string $value, ?string $diplomaId)
    {
        $query = Group::query();
        if ($diplomaId) {
            $query->where('academic_node_id', $diplomaId);
        }

        if (Str::isUuid($value)) {
            return $query->whereKey($value)->get();
        }

        $needle = mb_strtolower($value);
        $candidates = $query->get();
        $exact = $candidates->filter(fn (Group $group) => mb_strtolower((string) $group->name) === $needle)->values();
        if ($exact->isNotEmpty()) {
            return $exact;
        }

        $starts = $candidates->filter(
            fn (Group $group) => str_starts_with(mb_strtolower((string) $group->name), $needle)
        )->values();
        if ($starts->isNotEmpty()) {
            return $starts;
        }

        return $candidates->filter(
            fn (Group $group) => str_contains(mb_strtolower((string) $group->name), $needle)
        )->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, AcademicNode>
     */
    private function findDiplomas(string $value)
    {
        $query = AcademicNode::query()->where('level', 'diploma');
        if (Str::isUuid($value)) {
            return $query->whereKey($value)->get();
        }

        $needle = mb_strtolower($value);
        $candidates = $query->get();
        $exact = $candidates->filter(fn (AcademicNode $node) => mb_strtolower((string) $node->title) === $needle)->values();
        if ($exact->isNotEmpty()) {
            return $exact;
        }

        $starts = $candidates->filter(
            fn (AcademicNode $node) => str_starts_with(mb_strtolower((string) $node->title), $needle)
        )->values();
        if ($starts->isNotEmpty()) {
            return $starts;
        }

        return $candidates->filter(
            fn (AcademicNode $node) => str_contains(mb_strtolower((string) $node->title), $needle)
        )->values();
    }

    private function assignScope(User $user, AcademicNode $diploma, Group $group): void
    {
        AcademicScopeAssignment::query()->firstOrCreate([
            'user_id' => $user->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);

        if ($user->hasRole(RoleEnum::STUDENT->value)) {
        $student = $user->ensureStudentProfile();
        Enrollment::query()
            ->where('student_id', $student->id)
            ->where('group_id', '!=', $group->id)
            ->where('status', 'active')
            ->update(['status' => 'transferred', 'completed_at' => now()]);

        Enrollment::query()->updateOrCreate(
            ['student_id' => $student->id, 'group_id' => $group->id],
            ['status' => 'active', 'enrolled_at' => now(), 'completed_at' => null],
        );

        $targetGroupId = (string) $group->id;
        $targetGroupName = $group->name ?? $targetGroupId;
        $diplomaSlug = Str::slug($diploma->title, '_');

        $syncProgress = function (string $stId, string $grpId) use ($diplomaSlug) {
            $stId = trim($stId);
            $grpId = trim($grpId);
            if ($stId === '' || $grpId === '') {
                return;
            }
            try {
                StudentProgress::query()->updateOrCreate(
                    ['student_id' => $stId, 'group_id' => $grpId],
                    [
                        'diploma_id' => $diplomaSlug,
                        'current_module' => 1,
                        'current_session' => 1,
                        'status' => 'enrolled',
                    ]
                );
            } catch (QueryException $e) {
                if ($e->getCode() === '23505' || str_contains($e->getMessage(), '23505') || str_contains($e->getMessage(), 'unique constraint')) {
                    StudentProgress::query()
                        ->where('student_id', $stId)
                        ->where('group_id', $grpId)
                        ->update([
                            'diploma_id' => $diplomaSlug,
                            'status' => 'enrolled',
                        ]);
                } else {
                    throw $e;
                }
            }
        };

        $syncProgress((string) $student->id, $targetGroupId);
        if ($targetGroupName !== $targetGroupId) {
            $syncProgress((string) $student->id, $targetGroupName);
        }

        if ($student->external_id) {
            $extId = trim((string) $student->external_id);
            if ($extId !== '' && strtolower($extId) !== strtolower(trim((string) $student->id))) {
                $syncProgress($extId, $targetGroupId);
                if ($targetGroupName !== $targetGroupId) {
                    $syncProgress($extId, $targetGroupName);
                }
            }
        }
        }

        $group->fresh()?->syncActivationFromStaffing();
    }

    private function isUsersEmailUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $isUniqueState = in_array($sqlState, ['23505', '23000'], true)
            || (string) $exception->getCode() === '23505';

        if (! $isUniqueState) {
            return false;
        }

        $message = strtolower($exception->getMessage().' '.($exception->errorInfo[2] ?? ''));

        return str_contains($message, 'users_email_unique')
            || str_contains($message, 'users.email');
    }
}
