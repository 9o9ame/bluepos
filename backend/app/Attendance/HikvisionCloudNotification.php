<?php

namespace App\Attendance;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Only documented active access-control JSON notifications. Never persist raw
 * text, photos, templates, or metadata from unrelated alarm notifications. */
final class HikvisionCloudNotification
{
    public function parse(Request $request, string $serial): ?array
    {
        $contentType = strtolower((string) $request->header('Content-Type'));
        $multipart = str_starts_with($contentType, 'multipart/form-data');
        abort_if((int) $request->server('CONTENT_LENGTH', 0) > ($multipart ? 2097152 : 65536), 413);
        abort_unless($multipart || preg_match('~^(application/json|text/json)(;|$)~', $contentType), 415);
        $raw = $multipart ? $request->input('event_log') : $request->getContent();
        abort_unless(is_string($raw) && strlen($raw) > 0 && strlen($raw) <= 65536, 422);
        $body = json_decode($raw, true, 32);
        abort_unless(is_array($body) && ! array_is_list($body), 422);
        if (($body['eventType'] ?? null) !== 'AccessControllerEvent' || ($body['eventState'] ?? null) !== 'active') {
            return null;
        }
        $detail = $body['AccessControllerEvent'] ?? null;
        abort_unless(is_array($detail), 422);
        $major = $detail['majorEventType'] ?? $detail['major'] ?? null;
        $minor = $detail['subEventType'] ?? $detail['minor'] ?? null;
        $success = [1, 2, 16, 38, 40, 43, 46, 54, 57, 60, 63, 66, 69, 72, 75, 77];
        if (! is_int($major) || ! is_int($minor) || $major !== 5 || ! in_array($minor, $success, true)) {
            return null;
        }
        $employee = $detail['employeeNoString'] ?? $detail['employeeNo'] ?? null;
        $sequence = $detail['serialNo'] ?? $body['serialNo'] ?? null;
        $rawTime = $body['dateTime'] ?? null;
        if ((! is_string($employee) && ! is_int($employee)) || ! preg_match('/^[A-Za-z0-9_.:@-]{1,80}$/D', (string) $employee) ||
            (! is_string($sequence) && ! is_int($sequence)) || ! preg_match('/^[0-9]+$/D', (string) $sequence) || (int) $sequence <= 0 ||
            ! is_string($rawTime) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $rawTime)) {
            throw ValidationException::withMessages(['event' => 'Successful access event lacks a reliable employee, sequence, or timezone-aware timestamp.']);
        }
        try {
            $date = new \DateTimeImmutable($rawTime);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \RuntimeException;
            }
            $timestamp = $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
        } catch (\Throwable) {
            throw ValidationException::withMessages(['event' => 'Invalid device timestamp.']);
        }
        $status = $detail['attendanceStatus'] ?? '';
        $direction = match (is_string($status) ? strtolower($status) : '') {
            'checkin' => 'in', 'checkout' => 'out', default => 'unknown',
        };

        // Identical key to the local Digest gateway for cross-path replay safety.
        return ['event_key' => hash('sha256', json_encode([$serial, (string) $sequence, $timestamp, (string) $employee, $major, $minor], JSON_THROW_ON_ERROR)),
            'employee_device_id' => (string) $employee, 'occurred_at' => $timestamp, 'direction' => $direction];
    }
}
