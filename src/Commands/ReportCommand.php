<?php

namespace Keepsuit\Spyglass\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Markdown;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Spyglass;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * A read command for coding agents: Markdown by default, JSON with `--json`. Errors keep the format and exit with 1.
 *
 * @internal
 */
abstract class ReportCommand extends Command
{
    /**
     * @return array<string, mixed>
     */
    abstract protected function build(Reports $reports): array;

    /** Module that must be enabled. */
    protected ?string $module = null;

    protected string $title;

    public function handle(Spyglass $spyglass, Reports $reports): int
    {
        if ($this->module !== null && ! isset($spyglass->moduleClasses()[$this->module])) {
            return $this->failWith("The Spyglass {$this->module} module is disabled.");
        }

        try {
            $report = $this->build($reports);
        } catch (InvalidArgumentException $e) {
            return $this->failWith($e->getMessage());
        }

        return $this->write($this->option('json') ? $this->json($report) : Markdown::render($this->title, $report));
    }

    protected function failWith(string $message): int
    {
        $this->write($this->option('json') ? $this->json(['error' => $message]) : "Error: {$message}\n");

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Raw: the formatter would read tags such as `<error>` in stored messages.
     */
    protected function write(string $text): int
    {
        $this->output->write($text, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * `--since` as a duration (`30m`, `24h`, `7d`) or a date, in UTC when it has no timezone.
     */
    protected function since(mixed $since): CarbonInterface
    {
        $since = is_string($since) ? $since : '24h';

        if (preg_match('/^(\d+)([mhd])$/', $since, $match)) {
            return Date::now()->sub(['m' => 'minutes', 'h' => 'hours', 'd' => 'days'][$match[2]], (int) $match[1]);
        }

        try {
            return Date::parse($since, 'UTC');
        } catch (Throwable) {
            throw new InvalidArgumentException("Invalid --since [{$since}]: use a duration such as 30m, 24h, 7d, or a date.");
        }
    }

    protected function limit(mixed $limit): int
    {
        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > Reports::MAX_LIMIT) {
            throw new InvalidArgumentException('Invalid --limit: use a number from 1 to '.Reports::MAX_LIMIT.'.');
        }

        return (int) $limit;
    }

    protected function scope(mixed $scope): ?string
    {
        return is_string($scope) && $scope !== '' ? $scope : null;
    }
}
