<?php

declare(strict_types=1);

namespace App\BackupReplica\Domain;

/**
 * Where on the network the backups are copied: an SFTP server, a shared folder (SMB) or an S3-compatible store. Only
 * what each kind needs, and only characters that mean nothing to the program that reads it (deploy/backup/replicar.sh).
 */
final readonly class NetworkDestination
{
    public const string SFTP = 'sftp';
    public const string SMB = 'smb';
    public const string S3 = 's3';
    public const array TYPES = [self::SFTP, self::SMB, self::S3];

    private const string HOST = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D';
    private const string USER = '/^[\p{L}\p{N}_.@+$-](?:[\p{L}\p{N}_.@+$ -]{0,98}[\p{L}\p{N}_.@+$-])?$/Du';
    /** Folders separated by «/»; none begins or ends with a space. */
    private const string FOLDERS = '[\p{L}\p{N}_.-](?:[\p{L}\p{N}_. -]*[\p{L}\p{N}_.-])?(?:\/[\p{L}\p{N}_.-](?:[\p{L}\p{N}_. -]*[\p{L}\p{N}_.-])?)*';

    /** Field => what it must look like; the secret of SFTP and SMB travels obscured and admits anything. */
    private const array PATTERNS = [
        self::SFTP => ['host' => self::HOST, 'user' => self::USER, 'secret' => '/^.{1,256}$/Du', 'path' => '/^\/?'.self::FOLDERS.'$/Du'],
        self::SMB => ['host' => self::HOST, 'user' => self::USER, 'secret' => '/^.{1,256}$/Du', 'domain' => '/^[A-Za-z0-9._-]{0,64}$/D',
            'container' => '/^[\p{L}\p{N}_.$-](?:[\p{L}\p{N}_.$ -]{0,78}[\p{L}\p{N}_.$-])?$/Du', 'path' => '/^(?:'.self::FOLDERS.')?$/Du'],
        self::S3 => ['endpoint' => '/^https?:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?::\d{1,5})?$/D', 'region' => '/^[a-z0-9-]{1,40}$/D',
            'user' => '/^[A-Za-z0-9_.-]{3,128}$/D', 'secret' => '/^[A-Za-z0-9\/+=_.~-]{8,256}$/D',
            'container' => '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', 'path' => '/^(?:'.self::FOLDERS.')?$/Du'],
    ];
    private const array DEFAULT_PORT = [self::SFTP => 22, self::SMB => 445];
    private const int MAX_PATH = 255;

    /** @param array<string, string> $fields */
    private function __construct(public string $type, private array $fields)
    {
    }

    /** @return list<string> the fields to read for a kind of destination */
    public static function fieldsOf(string $type): array
    {
        return [...array_keys(self::PATTERNS[$type] ?? []), ...(isset(self::DEFAULT_PORT[$type]) ? ['port'] : [])];
    }

    /**
     * @param array<string, int|string|null> $data
     *
     * @return list<string> fields that are missing or badly written
     */
    public static function problems(string $type, array $data): array
    {
        $bad = [];
        foreach (self::PATTERNS[$type] ?? [] as $field => $pattern) {
            if (1 !== preg_match($pattern, (string) ($data[$field] ?? ''))) {
                $bad[] = $field;
            }
        }
        $path = (string) ($data['path'] ?? '');
        if (!\in_array('path', $bad, true) && (mb_strlen($path) > self::MAX_PATH || [] !== array_intersect(['.', '..'], explode('/', $path)))) {
            $bad[] = 'path';
        }
        $port = $data['port'] ?? null;
        if (isset(self::DEFAULT_PORT[$type]) && null !== $port && (!\is_int($port) || $port < 1 || $port > 65535)) {
            $bad[] = 'port';
        }

        return $bad;
    }

    /** @param array<string, int|string|null> $data */
    public static function from(string $type, array $data): self
    {
        if (!\in_array($type, self::TYPES, true) || [] !== self::problems($type, $data)) {
            throw new \InvalidArgumentException('Invalid backup destination');
        }
        $fields = [];
        foreach (self::fieldsOf($type) as $field) {
            $fields[$field] = (string) ($data[$field] ?? ('port' === $field ? self::DEFAULT_PORT[$type] ?? '' : ''));
        }

        return new self($type, $fields);
    }

    /** The server it connects to, as it was written. */
    public function server(): string
    {
        return $this->fields['endpoint'] ?? "{$this->fields['host']}:{$this->fields['port']}";
    }

    /** @return array<string, string> everything, with the secret: only for the file the replica service reads */
    public function withSecret(): array
    {
        return ['type' => $this->type, ...$this->fields];
    }

    /** @return array<string, int|string> what a screen or the audit may show: never the secret */
    public function visible(): array
    {
        $fields = array_diff_key($this->fields, ['secret' => true]);

        return ['type' => $this->type, ...$fields, ...(isset($fields['port']) ? ['port' => (int) $fields['port']] : [])];
    }
}
