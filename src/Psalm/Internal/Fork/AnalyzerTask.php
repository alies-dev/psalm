<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Crash\CrashContext;
use Throwable;

/**
 * @internal
 * @psalm-import-type TaintRegistrationResult from Codebase
 * @implements Task<int, TaintRegistrationResult, string>
 */
final class AnalyzerTask implements Task
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private string $file)
    {
    }
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): int
    {
        $pa = ProjectAnalyzer::getInstance();
        $codebase = $pa->getCodebase();
        $codebase->setTaintRegistrationChannel($channel);

        try {
            return Analyzer::analysisWorker($pa->getConfig(), $pa->progress, $this->file);
        } catch (Throwable $e) {
            throw CrashContext::forParent($e);
        } finally {
            $codebase->setTaintRegistrationChannel(null);
        }
    }
}
