<?php

namespace Tests\Feature;

use App\Services\TelegramService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Mockery\MockInterface;
use Tests\TestCase;

class BackupMediaCopyTest extends TestCase
{
    private const SOURCE = 'r2:sofikopi-media';

    private const DEST = 'gdrive:backup/sofikopi';

    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->messages = [];
        config(['filesystems.media_backup' => [
            'rclone_bin' => 'rclone',
            'source' => self::SOURCE,
            'dest' => self::DEST,
            'timeout' => 3600,
        ]]);
        config(['services.telegram.backup_chat_id' => '-100123']);
    }

    private function useBackup(array $override): void
    {
        config(['filesystems.media_backup' => array_merge(config('filesystems.media_backup'), $override)]);
    }

    private function fakeRclone(
        int $copyExit = 0,
        string $copyOut = '',
        string $copyErr = '',
        string $sourceJson = '{"count":10,"bytes":1000}',
        string $destJson = '{"count":10,"bytes":1000}',
    ): void {
        Process::fake(function ($process) use ($copyExit, $copyOut, $copyErr, $sourceJson, $destJson) {
            $command = is_array($process->command) ? $process->command : [$process->command];
            $config = config('filesystems.media_backup');

            if (in_array('copy', $command, true)) {
                return Process::result($copyOut, $copyErr, $copyExit);
            }
            if (in_array('size', $command, true) && in_array($config['dest'], $command, true)) {
                return Process::result($destJson);
            }
            if (in_array('size', $command, true)) {
                return Process::result($sourceJson);
            }

            return Process::result('');
        });
    }

    private function mockTelegram(bool $throws = false): MockInterface
    {
        return $this->mock(TelegramService::class, function (MockInterface $mock) use ($throws) {
            $expectation = $mock->shouldReceive('sendMessage')
                ->withArgs(function ($message, $mode = 'HTML', $chatId = null) {
                    $this->messages[] = ['message' => $message, 'mode' => $mode, 'chat' => $chatId];

                    return true;
                });
            if ($throws) {
                $expectation->andThrow(new \RuntimeException('telegram down'));
            } else {
                $expectation->andReturn(true);
            }
        });
    }

    private function copyLines(int $n): string
    {
        $out = '';
        for ($i = 1; $i <= $n; $i++) {
            $out .= "2027/01/01 03:00:00 INFO  : absensi/foto$i.jpg: Copied (new)\n";
        }

        return $out;
    }

    public function test_should_do_nothing_when_dest_is_empty(): void
    {
        $this->useBackup(['dest' => '']);
        Process::fake();
        $this->mock(TelegramService::class, fn (MockInterface $m) => $m->shouldNotReceive('sendMessage'));

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertNothingRan();
    }

    public function test_should_treat_whitespace_only_dest_as_empty(): void
    {
        $this->useBackup(['dest' => "   \t "]);
        Process::fake();
        $this->mock(TelegramService::class, fn (MockInterface $m) => $m->shouldNotReceive('sendMessage'));

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertNothingRan();
    }

    public function test_should_run_copy_with_ignore_existing_and_never_sync_or_delete(): void
    {
        $this->fakeRclone(copyOut: $this->copyLines(1));
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertRan(function ($process) {
            $c = $process->command;

            return is_array($c)
                && $c[0] === 'rclone'
                && $c[1] === 'copy'
                && $c[2] === self::SOURCE
                && $c[3] === self::DEST
                && in_array('--ignore-existing', $c, true);
        });
    }

    public function test_should_never_run_a_sync_or_delete_process(): void
    {
        $this->fakeRclone();
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertDidntRun(function ($process) {
            $c = is_array($process->command) ? $process->command : [$process->command];
            foreach ($c as $arg) {
                if ($arg === 'sync' || str_starts_with((string) $arg, '--delete')) {
                    return true;
                }
            }

            return false;
        });
        Process::assertRan(fn ($p) => is_array($p->command) && in_array('copy', $p->command, true));
    }

    public function test_should_run_size_json_for_source_and_dest(): void
    {
        $this->fakeRclone();
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertRan(fn ($p) => $p->command === ['rclone', 'size', self::SOURCE, '--json']);
        Process::assertRan(fn ($p) => $p->command === ['rclone', 'size', self::DEST, '--json']);
    }

    public function test_should_send_success_message_with_new_count_and_totals(): void
    {
        $this->fakeRclone(
            copyOut: $this->copyLines(3),
            sourceJson: '{"count":1234,"bytes":5000}',
            destJson: '{"count":1240,"bytes":5100}',
        );
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        $this->assertCount(1, $this->messages);
        $msg = $this->messages[0]['message'];
        $this->assertStringContainsString('3', $msg);
        $this->assertStringContainsString('1234', $msg);
        $this->assertStringContainsString('1240', $msg);
        $this->assertSame('HTML', $this->messages[0]['mode']);
        $this->assertSame('-100123', $this->messages[0]['chat']);
    }

    public function test_should_count_new_photos_from_stderr_too(): void
    {
        $this->fakeRclone(copyOut: '', copyErr: $this->copyLines(7));
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        $this->assertStringContainsString('7', $this->messages[0]['message']);
    }

    public function test_should_succeed_with_zero_new_when_no_copied_new_lines(): void
    {
        $this->fakeRclone(copyOut: "INFO : There was nothing to transfer\n");
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        $this->assertCount(1, $this->messages);
        $this->assertStringContainsString('0', $this->messages[0]['message']);
    }

    public function test_should_succeed_when_source_and_dest_counts_are_both_zero(): void
    {
        $this->fakeRclone(
            sourceJson: '{"count":0,"bytes":0}',
            destJson: '{"count":0,"bytes":0}',
        );
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        $this->assertCount(1, $this->messages);
    }

    public function test_should_send_failure_and_exit_one_when_copy_exit_code_is_nonzero(): void
    {
        $this->fakeRclone(copyExit: 1, copyErr: 'Failed to create file system: didn\'t find section in config file');
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(1);

        $this->assertCount(1, $this->messages);
        $this->assertStringContainsString('config file', $this->messages[0]['message']);
        Process::assertDidntRun(fn ($p) => is_array($p->command) && in_array('size', $p->command, true));
    }

    public function test_should_truncate_long_error_output_in_failure_message(): void
    {
        $this->fakeRclone(copyExit: 1, copyErr: str_repeat('E', 20000));
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(1);

        $this->assertLessThan(4096, mb_strlen($this->messages[0]['message']));
    }

    public function test_should_warn_and_exit_one_when_dest_count_is_less_than_source(): void
    {
        $this->fakeRclone(
            sourceJson: '{"count":500,"bytes":5000}',
            destJson: '{"count":499,"bytes":4990}',
        );
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(1);

        $this->assertCount(1, $this->messages);
        $this->assertStringContainsString('500', $this->messages[0]['message']);
        $this->assertStringContainsString('499', $this->messages[0]['message']);
    }

    public function test_should_fail_and_exit_one_when_size_output_is_not_valid_json(): void
    {
        $this->fakeRclone(sourceJson: 'bukan json', destJson: 'bukan json');
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(1);

        $this->assertCount(1, $this->messages);
    }

    public function test_should_not_crash_and_keep_exit_zero_when_telegram_throws_on_success(): void
    {
        $this->fakeRclone(copyOut: $this->copyLines(1));
        $this->mockTelegram(throws: true);

        $this->artisan('media:backup-copy')->assertExitCode(0);
    }

    public function test_should_not_crash_and_exit_one_when_telegram_throws_on_failure(): void
    {
        $this->fakeRclone(copyExit: 1, copyErr: 'boom');
        $this->mockTelegram(throws: true);

        $this->artisan('media:backup-copy')->assertExitCode(1);
    }

    public function test_should_use_configured_rclone_bin_for_every_call(): void
    {
        $this->useBackup(['rclone_bin' => '/home/x/bin/rclone']);
        $this->fakeRclone();
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertRan(fn ($p) => is_array($p->command) && $p->command[0] === '/home/x/bin/rclone' && $p->command[1] === 'copy');
        Process::assertRan(fn ($p) => $p->command === ['/home/x/bin/rclone', 'size', self::SOURCE, '--json']);
        Process::assertRan(fn ($p) => $p->command === ['/home/x/bin/rclone', 'size', self::DEST, '--json']);
        Process::assertDidntRun(fn ($p) => is_array($p->command) && $p->command[0] === 'rclone');
    }

    public function test_should_pass_source_and_dest_with_spaces_as_single_arguments(): void
    {
        $source = 'r2:bucket name/dir & x';
        $dest = 'gdrive:My Backup/foto é 写真';
        $this->useBackup(['source' => $source, 'dest' => $dest]);
        $this->fakeRclone();
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertRan(fn ($p) => is_array($p->command)
            && $p->command[1] === 'copy'
            && $p->command[2] === $source
            && $p->command[3] === $dest);
    }

    public function test_should_pass_configured_timeout_to_process(): void
    {
        $this->useBackup(['timeout' => 1234]);
        $this->fakeRclone();
        $this->mockTelegram();

        $this->artisan('media:backup-copy')->assertExitCode(0);

        Process::assertRan(fn ($p) => is_array($p->command)
            && $p->command[1] === 'copy'
            && (int) $p->timeout === 1234);
    }

    public function test_should_schedule_backup_command_weekly_on_sunday_at_three(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('media:backup-copy', $output);
        $this->assertMatchesRegularExpression('/0\s+3 \* \* 0\s+php artisan media:backup-copy/', $output);
    }
}
