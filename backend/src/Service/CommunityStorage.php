<?php

namespace App\Service;

use RuntimeException;

final class CommunityStorage
{
    private string $dataDir;
    private string $dataFile;
    private string $rateLimitsFile;
    private string $uploadsDir;
    private string $sessionsDir;

    public function __construct()
    {
        $runtimeDir = dirname(__DIR__, 2) . '/var';
        $this->dataDir = $runtimeDir . '/data';
        $this->dataFile = $this->dataDir . '/community.json';
        $this->rateLimitsFile = $this->dataDir . '/rate-limits.json';
        $this->uploadsDir = $runtimeDir . '/uploads/comments';
        $this->sessionsDir = $runtimeDir . '/sessions';
    }

    public function read(): array
    {
        $this->ensureStore();
        $handle = fopen($this->dataFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Community-Speicher konnte nicht geöffnet werden.');
        }

        if (!flock($handle, LOCK_SH)) {
            fclose($handle);
            throw new RuntimeException('Community-Speicher konnte nicht gesperrt werden.');
        }

        try {
            return $this->decode($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param callable(array &$data): void $mutator */
    public function update(callable $mutator): array
    {
        $this->ensureStore();
        $handle = fopen($this->dataFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Community-Speicher konnte nicht geöffnet werden.');
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException('Community-Speicher konnte nicht gesperrt werden.');
        }

        try {
            $data = $this->decode($handle);
            $mutator($data);
            $encoded = json_encode($this->normalise($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new RuntimeException('Community-Daten konnten nicht serialisiert werden.');
            }

            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, $encoded . PHP_EOL) === false || !fflush($handle)) {
                throw new RuntimeException('Community-Daten konnten nicht gespeichert werden.');
            }

            return $this->normalise($data);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function uploadsDir(): string
    {
        if (!is_dir($this->uploadsDir) && !mkdir($this->uploadsDir, 0775, true) && !is_dir($this->uploadsDir)) {
            throw new RuntimeException('Upload-Verzeichnis konnte nicht angelegt werden.');
        }

        return $this->uploadsDir;
    }

    public function sessionsDir(): string
    {
        if (!is_dir($this->sessionsDir) && !mkdir($this->sessionsDir, 0775, true) && !is_dir($this->sessionsDir)) {
            throw new RuntimeException('Session-Verzeichnis konnte nicht angelegt werden.');
        }

        return $this->sessionsDir;
    }

    public function deleteImage(?string $filename): void
    {
        if (!is_string($filename) || $filename === '') {
            return;
        }

        $safeFilename = basename($filename);
        $path = $this->uploadsDir() . '/' . $safeFilename;
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function allowRate(string $scope, string $identity, int $maxAttempts, int $windowSeconds): bool
    {
        if ($maxAttempts < 1 || $windowSeconds < 1) {
            return false;
        }

        $this->ensureStore();
        $handle = fopen($this->rateLimitsFile, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            return false;
        }

        try {
            rewind($handle);
            $decoded = json_decode((string) stream_get_contents($handle), true);
            $limits = is_array($decoded) ? $decoded : [];
            $now = time();
            $cutoff = $now - $windowSeconds;
            $key = hash('sha256', $scope . "\0" . $identity);
            $attempts = array_values(array_filter(
                is_array($limits[$key] ?? null) ? $limits[$key] : [],
                static fn ($timestamp): bool => is_int($timestamp) || (is_string($timestamp) && ctype_digit($timestamp))
            ));
            $attempts = array_values(array_filter($attempts, static fn ($timestamp): bool => (int) $timestamp > $cutoff));
            $allowed = count($attempts) < $maxAttempts;
            if ($allowed) {
                $attempts[] = $now;
            }
            $limits = array_filter($limits, static fn ($timestamps): bool => is_array($timestamps));
            if ($attempts !== []) {
                $limits[$key] = $attempts;
            } else {
                unset($limits[$key]);
            }

            $encoded = json_encode($limits, JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                return false;
            }
            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, $encoded . PHP_EOL) === false || !fflush($handle)) {
                return false;
            }

            return $allowed;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function notificationSettingsForAdmin(): array
    {
        return $this->read()['notificationSettings']['admin'];
    }

    public function notificationSettingsForModerator(string $userId): array
    {
        $settings = $this->read()['notificationSettings']['moderators'][$userId] ?? null;
        return is_array($settings) ? $settings : $this->normaliseNotificationSettings(null, false);
    }

    public function saveNotificationSettings(string $audience, string $identity, array $settings): array
    {
        $isAdmin = $audience === 'admin';
        $normalized = $this->normaliseNotificationSettings($settings, $isAdmin);
        $updated = $this->update(static function (array &$data) use ($isAdmin, $identity, $normalized): void {
            $data['notificationSettings'] ??= ['admin' => [], 'moderators' => []];
            if ($isAdmin) {
                $data['notificationSettings']['admin'] = $normalized;
                return;
            }
            $data['notificationSettings']['moderators'] ??= [];
            $data['notificationSettings']['moderators'][$identity] = $normalized;
        });

        return $isAdmin
            ? $updated['notificationSettings']['admin']
            : $updated['notificationSettings']['moderators'][$identity];
    }

    /** @return array{feedback: array<string, array{up: int, down: int}>, comments: list<array<string, mixed>>, workshops: list<array<string, mixed>>, bugReports: list<array<string, mixed>>, staffChat: list<array<string, mixed>>, notificationSettings: array{admin: array<string, bool>, moderators: array<string, array<string, bool>>}} */
    private function decode($handle): array
    {
        rewind($handle);
        $contents = stream_get_contents($handle);
        if (!is_string($contents) || trim($contents) === '') {
            return $this->emptyStore();
        }

        $decoded = json_decode($contents, true);
        return is_array($decoded) ? $this->normalise($decoded) : $this->emptyStore();
    }

    private function ensureStore(): void
    {
        if (!is_dir($this->dataDir) && !mkdir($this->dataDir, 0775, true) && !is_dir($this->dataDir)) {
            throw new RuntimeException('Datenverzeichnis konnte nicht angelegt werden.');
        }

        if (!is_file($this->dataFile)) {
            file_put_contents($this->dataFile, json_encode($this->emptyStore(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL, LOCK_EX);
        }
    }

    private function normalise(array $data): array
    {
        $feedback = [];
        foreach (($data['feedback'] ?? []) as $guide => $counts) {
            if (!is_string($guide) || !is_array($counts)) {
                continue;
            }
            $feedback[$guide] = [
                'up' => max(0, (int) ($counts['up'] ?? 0)),
                'down' => max(0, (int) ($counts['down'] ?? 0)),
            ];
        }

        $comments = [];
        foreach (($data['comments'] ?? []) as $comment) {
            if (is_array($comment) && isset($comment['id'], $comment['guide'])) {
                $subscriberUserIds = is_array($comment['subscriberUserIds'] ?? null) ? $comment['subscriberUserIds'] : [];
                $comment['subscriberUserIds'] = array_values(array_unique(array_filter(
                    $subscriberUserIds,
                    static fn ($userId): bool => is_string($userId) && preg_match('/^[a-f0-9]{32}$/', $userId) === 1,
                )));
                if (($comment['kind'] ?? null) === 'repair_answer') {
                    $rawVotes = is_array($comment['votes'] ?? null) ? $comment['votes'] : [];
                    $voterKeys = [];
                    foreach (($rawVotes['voterKeys'] ?? []) as $voterKey => $vote) {
                        if (is_string($voterKey) && preg_match('/^[a-f0-9]{64}$/', $voterKey) === 1 && in_array($vote, ['up', 'down'], true)) {
                            $voterKeys[$voterKey] = $vote;
                        }
                    }
                    $comment['votes'] = [
                        'up' => max(0, (int) ($rawVotes['up'] ?? 0)),
                        'down' => max(0, (int) ($rawVotes['down'] ?? 0)),
                        'voterKeys' => $voterKeys,
                    ];
                }
                $comments[] = $comment;
            }
        }

        $workshops = [];
        foreach (($data['workshops'] ?? []) as $workshop) {
            if (!is_array($workshop) || !isset($workshop['id'], $workshop['name'], $workshop['country'], $workshop['postalCode'], $workshop['city'])) {
                continue;
            }
            $workshop['status'] = in_array($workshop['status'] ?? null, ['pending', 'approved', 'rejected'], true)
                ? $workshop['status']
                : 'pending';
            $workshop['website'] = is_string($workshop['website'] ?? null) ? $workshop['website'] : '';
            $workshop['street'] = is_string($workshop['street'] ?? null) ? $workshop['street'] : '';
            $workshop['postalCode'] = is_string($workshop['postalCode'] ?? null) ? $workshop['postalCode'] : '';
            $workshop['city'] = is_string($workshop['city'] ?? null) ? $workshop['city'] : '';
            $workshops[] = $workshop;
        }

        $bugReports = [];
        foreach (($data['bugReports'] ?? []) as $bugReport) {
            if (is_array($bugReport) && isset($bugReport['id'])) {
                $bugReports[] = $bugReport;
            }
        }

        $staffChat = [];
        foreach (($data['staffChat'] ?? []) as $message) {
            if (is_array($message) && isset($message['id'], $message['authorId'], $message['authorName'], $message['authorRole'], $message['body'], $message['createdAt'])) {
                $staffChat[] = $message;
            }
        }

        $rawNotificationSettings = is_array($data['notificationSettings'] ?? null) ? $data['notificationSettings'] : [];
        $moderatorSettings = [];
        foreach (($rawNotificationSettings['moderators'] ?? []) as $userId => $settings) {
            if (is_string($userId) && $userId !== '') {
                $moderatorSettings[$userId] = $this->normaliseNotificationSettings($settings, false);
            }
        }

        return [
            'feedback' => $feedback,
            'searchGaps' => is_array($data['searchGaps'] ?? null) ? $data['searchGaps'] : [],
            'comments' => $comments,
            'workshops' => $workshops,
            'bugReports' => $bugReports,
            'staffChat' => $staffChat,
            'notificationSettings' => [
                'admin' => $this->normaliseNotificationSettings($rawNotificationSettings['admin'] ?? null, true),
                'moderators' => $moderatorSettings,
            ],
        ];
    }

    private function emptyStore(): array
    {
        return [
            'feedback' => [],
            'comments' => [],
            'workshops' => [],
            'bugReports' => [],
            'staffChat' => [],
            'notificationSettings' => [
                'admin' => $this->normaliseNotificationSettings(null, true),
                'moderators' => [],
            ],
        ];
    }

    private function normaliseNotificationSettings(mixed $settings, bool $isAdmin): array
    {
        $settings = is_array($settings) ? $settings : [];

        return [
            'comments' => ($settings['comments'] ?? true) === true,
            'wiki' => ($settings['wiki'] ?? true) === true,
            'repair' => ($settings['repair'] ?? true) === true,
            'bugs' => ($settings['bugs'] ?? true) === true,
            'registration' => $isAdmin && (($settings['registration'] ?? true) === true),
        ];
    }
}
