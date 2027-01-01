<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class ZipStream
{
    private const LIMIT16 = 0xffff;
    private const LIMIT32 = 0xffffffff;
    private array $entries = [];
    private array $files = [];
    private int $directoryOffset = 0;
    private int $directorySize = 0;

    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $path = $row['path'];
            $folder = $row['type'] === 'folder';
            if (strlen($path) + (int) $folder > self::LIMIT16) {
                throw new DriveError('too_large', 413);
            }
            foreach (explode('/', $path) as $segment) {
                Tree::name($segment);
            }
            if (isset($this->entries[$path])) {
                throw new DriveError('conflict', 409);
            }
            $size = $folder ? 0 : (int) $row['size_bytes'];
            $key = $folder ? '' : $row['storage_key'];
            if (!$folder) {
                fclose(Storage::open($key, $size));
                $this->files[] = (int) $row['id'];
            }
            $stamp = max(315532800, min((int) $row['updated_at'], 4354819199));
            $entry = [
                'name' => $path . ($folder ? '/' : ''),
                'folder' => $folder,
                'key' => $key,
                'size' => $size,
                'time' => ((int) gmdate('G', $stamp) << 11) | ((int) gmdate('i', $stamp) << 5)
                    | ((int) gmdate('s', $stamp) >> 1),
                'date' => (((int) gmdate('Y', $stamp) - 1980) << 9) | ((int) gmdate('n', $stamp) << 5)
                    | (int) gmdate('j', $stamp),
                'offset' => $this->directoryOffset,
                'crc' => 0,
            ];
            $this->entries[$path] = $entry;
            $this->directoryOffset += strlen(self::header($entry, false)) + $size;
            if (!$folder) {
                $this->directoryOffset += $size >= self::LIMIT32 ? 24 : 16;
            }
            $this->directorySize += strlen(self::header($entry, true));
        }
    }

    public function ids(): array
    {
        return $this->files;
    }

    public function size(): int
    {
        return $this->directoryOffset + $this->directorySize + strlen($this->end());
    }

    private static function header(array $entry, bool $central): string
    {
        $large = $entry['size'] >= self::LIMIT32;
        $far = $entry['offset'] >= self::LIMIT32;
        $declaredSize = $central ? $entry['size'] : 0;
        $extra = $large ? pack('PP', $declaredSize, $declaredSize) : '';
        if ($central && $far) {
            $extra .= pack('P', $entry['offset']);
        }
        if ($extra !== '') {
            $extra = pack('vv', 1, strlen($extra)) . $extra;
        }
        $size32 = $large ? self::LIMIT32 : $declaredSize;
        $header = $central ? pack('Vv', 0x02014b50, 0x032d) : pack('V', 0x04034b50);
        $header .= pack(
            'vvvvvVVVvv',
            $large || $far ? 45 : 20,
            $entry['folder'] ? 0x0800 : 0x0808,
            0,
            $entry['time'],
            $entry['date'],
            $central ? $entry['crc'] : 0,
            $size32,
            $size32,
            strlen($entry['name']),
            strlen($extra)
        );
        if ($central) {
            $attributes = $entry['folder'] ? (040755 << 16) | 0x10 : 0100644 << 16;
            $header .= pack('vvvVV', 0, 0, 0, $attributes, min($entry['offset'], self::LIMIT32));
        }
        return $header . $entry['name'] . $extra;
    }

    private function end(): string
    {
        $count = count($this->entries);
        $records = '';
        if ($count >= self::LIMIT16 || max($this->directorySize, $this->directoryOffset) >= self::LIMIT32) {
            $records = pack(
                'VPvvVVPPPP',
                0x06064b50,
                44,
                45,
                45,
                0,
                0,
                $count,
                $count,
                $this->directorySize,
                $this->directoryOffset
            );
            $records .= pack('VVPV', 0x07064b50, 0, $this->directoryOffset + $this->directorySize, 1);
        }
        return $records . pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            min($count, self::LIMIT16),
            min($count, self::LIMIT16),
            min($this->directorySize, self::LIMIT32),
            min($this->directoryOffset, self::LIMIT32),
            0
        );
    }

    public function stream(callable $write): void
    {
        foreach ($this->entries as &$entry) {
            $write(self::header($entry, false));
            if ($entry['folder']) {
                continue;
            }
            $stream = Storage::open($entry['key'], $entry['size']);
            $hash = hash_init('crc32b');
            try {
                Transfer::copy($stream, $entry['size'], static function (string $bytes) use ($hash, $write) {
                    hash_update($hash, $bytes);
                    $write($bytes);
                });
            } finally {
                fclose($stream);
            }
            $entry['crc'] = hexdec(hash_final($hash));
            $write(pack(
                $entry['size'] >= self::LIMIT32 ? 'VVPP' : 'VVVV',
                0x08074b50,
                $entry['crc'],
                $entry['size'],
                $entry['size']
            ));
        }
        unset($entry);
        foreach ($this->entries as $entry) {
            $write(self::header($entry, true));
        }
        $write($this->end());
    }
}
