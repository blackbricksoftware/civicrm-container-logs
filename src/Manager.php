<?php

namespace BlackBrickSoftware\CiviCRMContainerLogs;

use Civi\Api4\Entity;
use Civi\Core\LogManager;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Level;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;

class Manager
{

    /**
     * List of registered log channels
     */
    private array $channels = [];

    /**
     * Re-entrancy guard. Building a channel logger (below) can itself
     * trigger a log call (e.g. via Civi::settings() emitting a notice, or
     * a bootstrap warning) before the channel is cached. Without this
     * guard that re-entrant call recurses into getLog() again for a
     * channel that also isn't cached yet, and so on, until memory is
     * exhausted. When re-entered, we skip straight to a minimal logger
     * that cannot itself trigger further logging.
     */
    private static bool $building = false;

    /**
     * Minimal re-entrant loggers, keyed by channel. Kept separate from
     * $channels so a re-entrant lookup never blocks the real logger from
     * being built and cached once the outer getLog() call completes.
     *
     * @var array<string, LoggerInterface>
     */
    private array $minimalLoggers = [];

    /**
     * Find or create a logger.
     *
     * This implementation will look for a service "log.{NAME}". If none is
     * defined, then it will fallback to the "psr_log" service.
     *
     * @param string $channel
     *   Symbolic name of the intended log.
     *   This should correlate to a service "log.{NAME}".
     *
     * @return \Psr\Log\LoggerInterface
     */
    public function getLog($channel = 'default'): LoggerInterface
    {
        if (isset($this->channels[$channel])) {
            return $this->channels[$channel];
        }

        if (self::$building) {
            // Re-entrant call detected — do not recurse into the normal
            // build path (which is what caused the re-entrancy). Hand
            // back a minimal, self-contained stderr logger instead.
            return $this->getMinimalLogger($channel);
        }

        self::$building = true;

        try {

            if (!class_exists('\Monolog\Logger')) {
                throw new \RuntimeException('error triggered before stack fully loaded');
            }

            // Precedence: PHP constant `CIVICRM_CONTAINER_LOGS_LEVEL`
            // (e.g. `define(…)` in civicrm.settings.php) wins; otherwise
            // read the Civi setting (which itself resolves env var →
            // $civicrm_setting → DB → default).
            $levelName = defined('CIVICRM_CONTAINER_LOGS_LEVEL')
                ? (string) CIVICRM_CONTAINER_LOGS_LEVEL
                : (string) (\Civi::settings()->get('container_logs_level') ?: 'debug');
            $logLevel = Level::fromName($levelName);

            $logger = $this->getLogger($channel);

            $psrProcessor = new PsrLogMessageProcessor;
            $logger->pushProcessor($psrProcessor);

            $handler = new StreamHandler('php://stderr', $logLevel);

            $formatter = new JsonFormatter;
            $handler->setFormatter($formatter);

            $logger->pushHandler($handler);

            $this->channels[$channel] = $logger;

            return $this->channels[$channel];

        } catch (\Throwable $e) {
            return $this->getBuiltInLogger($channel);
        } finally {
            self::$building = false;
        }
    }

    /**
     * A logger that cannot recurse: no Civi::settings(), no service
     * lookups, just a bare Monolog stream (or, failing that, a
     * NullLogger). Used only when re-entrancy is detected.
     *
     * @param string $channel
     *
     * @return \Psr\Log\LoggerInterface
     */
    protected function getMinimalLogger(string $channel): LoggerInterface
    {
        if (isset($this->minimalLoggers[$channel])) {
            return $this->minimalLoggers[$channel];
        }

        try {
            $logger = new Logger($this->getChannelName($channel) . '.reentrant');
            $logger->pushHandler(new StreamHandler('php://stderr', Level::Debug));
            return $this->minimalLoggers[$channel] = $logger;
        } catch (\Throwable $e) {
            // Not cached: construction may succeed on a later attempt.
            return new \Psr\Log\NullLogger();
        }
    }

    /**
     * Get the channel name.
     *
     * This version of the name is intended for system wide use so we
     * include civicrm to disambiguation from other potential applications.
     *
     * @param string $channel
     *
     * @return string
     */
    protected function getChannelName(string $channel): string
    {
        return 'civicrm' . ($channel === 'default' ? '' : '.' . $channel);
    }

    /**
     * @param string $channel
     *
     * @return \Monolog\Logger
     */
    protected function getLogger(string $channel): Logger
    {
        return new Logger($this->getChannelName($channel));
    }

    /**
     * @param string $channel
     *
     * @return \Psr\Log\LoggerInterface
     */
    protected function getBuiltInLogger(string $channel): LoggerInterface
    {
        $manager = new LogManager();
        return $manager->getLog($channel);
    }
}
