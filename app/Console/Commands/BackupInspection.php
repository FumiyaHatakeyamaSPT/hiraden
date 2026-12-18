<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class BackupInspection extends Command
{
    protected $signature = 'inspection:backup {--cleanup-legacy : 旧版のバックアップを停止した後、旧形式の一時ファイルも回収する}';

    protected $description = '専用DBと非公開添付ファイルを暗号化して日次保管';

    public function handle(): int
    {
        $folder = config('inspection.backup_path');
        File::ensureDirectoryExists($folder, 0700);
        $lock = fopen($folder.'/.inspection-backup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('バックアップの実行ロックを開けません。');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB, $busy)) {
                $this->error($busy ? 'バックアップは既に実行中です。' : 'バックアップの実行ロックを取得できません。');

                return self::FAILURE;
            }
            $this->removeInterruptedWork($folder);

            return $this->backup($folder);
        } finally {
            fclose($lock);
        }
    }

    private function removeInterruptedWork(string $folder): void
    {
        $prefix = '.inspection-backup-';
        foreach (new FilesystemIterator($folder) as $entry) {
            if ($entry->isLink() || ! $entry->isDir()) {
                continue;
            }
            $name = $entry->getFilename();
            if (str_starts_with($name, $prefix) && Str::isUuid(substr($name, strlen($prefix)), 4)) {
                $this->removeWorkspace($entry->getPathname());
            } elseif ($this->option('cleanup-legacy') && strlen($name) === 37 && str_starts_with($name, '.') && Str::isUuid(substr($name, 1), 4)) {
                $this->removeLegacyDump($entry->getPathname());
            }
        }
    }

    private function removeLegacyDump(string $directory): void
    {
        $names = [];
        foreach (new FilesystemIterator($directory) as $entry) {
            if ($entry->isLink() || ! $entry->isFile() || ! preg_match('/\A(?:database\.sql|database\.sqlite(?:-journal|-wal|-shm)?|backup\.zip(?:\.[a-zA-Z0-9]{6})?)\z/', $entry->getFilename())) {
                $this->warn('旧形式の候補に別のファイルがあります。保管先を確認してください。');

                return;
            }
            $names[] = $entry->getFilename();
        }
        if (in_array('database.sql', $names, true) || in_array('database.sqlite', $names, true)) {
            $this->removeWorkspace($directory);
        }
    }

    private function removeWorkspace(string $directory): void
    {
        File::deleteDirectory($directory);
        clearstatcache(true, $directory);
        if (file_exists($directory)) {
            throw new RuntimeException('バックアップの一時ディレクトリを削除できません。');
        }
    }

    private function backup(string $folder): int
    {
        $key = config('inspection.backup_key');
        if (! $key || strlen($key) < 24) {
            $this->error('バックアップ用の鍵を24文字以上で設定してください。');

            return self::FAILURE;
        }
        $tmp = $folder.'/.inspection-backup-'.Str::uuid();
        File::makeDirectory($tmp, 0700);
        try {
            $driver = DB::connection()->getDriverName();
            $dump = $tmp.($driver === 'sqlite' ? '/database.sqlite' : '/database.sql');
            if ($driver === 'sqlite') {
                DB::statement('VACUUM INTO '.DB::connection()->getPdo()->quote($dump));
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $cfg = DB::connection()->getConfig();
                $cmd = [config('inspection.dump_binary'), '--no-defaults', '--single-transaction', '--quick', '--no-tablespaces', '--skip-lock-tables', '--user='.$cfg['username'], '--result-file='.$dump];
                if (! empty($cfg['unix_socket'])) {
                    $cmd[] = '--protocol=SOCKET';
                    $cmd[] = '--socket='.$cfg['unix_socket'];
                } else {
                    $cmd[] = '--host='.$cfg['host'];
                    $cmd[] = '--port='.$cfg['port'];
                }
                $help = (new Process([config('inspection.dump_binary'), '--no-defaults', '--help']))->mustRun()->getOutput();
                if (str_contains($help, 'set-gtid-purged')) {
                    $cmd[] = '--set-gtid-purged=OFF';
                }
                $cmd[] = $cfg['database'];
                (new Process($cmd, null, ['MYSQL_PWD' => $cfg['password']], null, 1800))->mustRun();
            } else {
                throw new RuntimeException('未対応のDB形式です。');
            }
            $files = [basename($dump) => $dump];
            foreach (File::allFiles(config('inspection.attachments_path')) as $file) {
                if (! $file->isLink() && $file->getFilename() !== '.gitignore') {
                    $files['attachments/'.$file->getRelativePathname()] = $file->getPathname();
                }
            }
            $zipPath = $tmp.'/backup.zip';
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
                throw new RuntimeException('保管ファイルを作成できません。');
            }
            foreach ($files as $name => $source) {
                if (! $zip->addFile($source, $name) || ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $key)) {
                    throw new RuntimeException('暗号化に失敗しました。');
                }
            }
            if (! $zip->close() || $zip->open($zipPath, ZipArchive::RDONLY) !== true || $zip->numFiles !== count($files)) {
                throw new RuntimeException('保管ファイルの検証に失敗しました。');
            }
            $zip->setPassword($key);
            foreach ($files as $name => $source) {
                $stream = $zip->getStream($name);
                if (! $stream) {
                    throw new RuntimeException('復号できません。');
                }
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                fclose($stream);
                if (! hash_equals(hash_file('sha256', $source), hash_final($hash))) {
                    throw new RuntimeException('保管内容が一致しません。');
                }
            }
            $zip->close();
            $date = now('Asia/Tokyo');
            $file = $folder.'/inspection-'.$date->toDateString().'.zip';
            chmod($zipPath, 0600);
            if (! rename($zipPath, $file)) {
                throw new RuntimeException('保管ファイルを確定できません。');
            }
            $cutoff = $date->copy()->subDays(13)->toDateString();
            foreach (glob($folder.'/inspection-????-??-??.zip') as $old) {
                if (substr(basename($old), 11, 10) < $cutoff) {
                    File::delete($old);
                }
            }
            $this->info('バックアップと復号照合が完了しました。');

            return self::SUCCESS;
        } finally {
            $this->removeWorkspace($tmp);
        }
    }
}
