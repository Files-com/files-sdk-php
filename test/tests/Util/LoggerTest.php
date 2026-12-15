<?php

declare(strict_types=1);

namespace Files;

use PHPUnit\Framework\TestCase;

class LoggerTest extends TestCase
{
    public function testInvalidLogLevelsUseTheDefaultWarningThreshold()
    {
        $originalLevel = Files::$logLevel;
        $originalOutput = Logger::getOutputStream();
        $output = fopen('php://memory', 'w+');
        Logger::setOutputStream($output);

        try {
            $invalidLevels = ['info', '4', 5, null];
            foreach ($invalidLevels as $level) {
                Files::$logLevel = $level;
                Logger::warn('default warning');
                Logger::info('unexpected info');
                Logger::debug('unexpected debug');
            }

            Files::$logLevel = LogLevel::NONE;
            Logger::warn('unexpected warning');
            Files::$logLevel = LogLevel::DEBUG;
            Logger::debug('explicit debug');

            rewind($output);
            $logs = stream_get_contents($output);
            $this->assertSame(count($invalidLevels), substr_count($logs, 'default warning'));
            $this->assertFalse(strpos($logs, 'unexpected'));
            $this->assertNotFalse(strpos($logs, 'explicit debug'));
        } finally {
            Files::$logLevel = $originalLevel;
            Logger::setOutputStream($originalOutput);
            fclose($output);
        }
    }
}
