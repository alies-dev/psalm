<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Closure;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Plugin\EventHandler\AddCallTaintsInterface;
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeExistenceCheckInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\AfterEveryFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterMethodCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\ClassFilePathProviderInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeExistenceCheckEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Plugin\EventHandler\Event\AfterEveryFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterMethodCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Plugin\EventHandler\StringInterpreterInterface;
use Psalm\Type\Atomic\TLiteralString;
use Throwable;

use function array_values;
use function count;
use function is_bool;
use function is_subclass_of;

/**
 * @internal
 */
final class EventDispatcher
{
    /** @var list<class-string> the classes registerClass() was given, in order */
    private array $registered = [];

    /** @var array<string, int> how many times registering the plugins registered each class */
    private array $plugin_registrations = [];

    private bool $registering_plugins = false;

    /** @var (Closure(): void)|null */
    private ?Closure $late_registration_listener = null;

    /**
     * Static methods to be called after method checks have completed
     *
     * @var list<class-string<AfterMethodCallAnalysisInterface>>
     */
    private array $after_method_checks = [];

    /**
     * Static methods to be called after project function checks have completed
     *
     * Called after function calls to functions defined in the project.
     *
     * Allows influencing the return type and adding of modifications.
     *
     * @var list<class-string<AfterFunctionCallAnalysisInterface>>
     */
    public array $after_function_checks = [];

    /**
     * Static methods to be called after every function call
     *
     * Called after each function call, including php internal functions.
     *
     * Cannot change the call or influence its return type
     *
     * @var list<class-string<AfterEveryFunctionCallAnalysisInterface>>
     */
    public array $after_every_function_checks = [];

    /**
     * Static methods to be called before expression checks are completed
     *
     * @var list<class-string<BeforeExpressionAnalysisInterface>>
     */
    public array $before_expression_checks = [];

    /**
     * Static methods to be called after expression checks have completed
     *
     * @var list<class-string<AfterExpressionAnalysisInterface>>
     */
    public array $after_expression_checks = [];

    /**
     * Static methods to be called before statement checks are processed
     *
     * @var list<class-string<BeforeStatementAnalysisInterface>>
     */
    public array $before_statement_checks = [];

    /**
     * Static methods to be called after statement checks have completed
     *
     * @var list<class-string<AfterStatementAnalysisInterface>>
     */
    public array $after_statement_checks = [];

    /**
     * Static methods to be called after method checks have completed
     *
     * @var list<class-string<StringInterpreterInterface>>
     */
    public array $string_interpreters = [];

    /**
     * Static methods to be called after classlike exists checks have completed
     *
     * @var list<class-string<AfterClassLikeExistenceCheckInterface>>
     */
    public array $after_classlike_exists_checks = [];

    /**
     * Static methods to be called after classlike checks have completed
     *
     * @var list<class-string<AfterClassLikeAnalysisInterface>>
     */
    public array $after_classlike_checks = [];

    /**
     * Static methods to be called after classlikes have been scanned
     *
     * @var list<class-string<AfterClassLikeVisitInterface>>
     */
    private array $after_visit_classlikes = [];

    /**
     * Static methods to be called after codebase has been populated
     *
     * @var list<class-string<AfterCodebasePopulatedInterface>>
     */
    public array $after_codebase_populated = [];

    /**
     * @var list<class-string<BeforeAddIssueInterface>>
     */
    private array $before_add_issue = [];

    /**
     * Static methods to be called after codebase has been populated
     *
     * @var list<class-string<AfterAnalysisInterface>>
     */
    public array $after_analysis = [];

    /**
     * Static methods to be called after a file has been analyzed
     *
     * @var list<class-string<AfterFileAnalysisInterface>>
     */
    public array $after_file_checks = [];

    /**
     * Static methods to be called before a file is analyzed
     *
     * @var list<class-string<BeforeFileAnalysisInterface>>
     */
    public array $before_file_checks = [];

    /**
     * Static methods to be called to determine the file path a of a class
     * not autoloadable using composer, but autoloadable through another autoloader
     * (to avoid actually autoloading and parsing the class).
     *
     * @var list<class-string<ClassFilePathProviderInterface>>
     */
    public array $file_path_provider_interface = [];

    /**
     * Static methods to be called after functionlike checks have completed
     *
     * @var list<class-string<AfterFunctionLikeAnalysisInterface>>
     */
    public array $after_functionlike_checks = [];

    /**
     * Static methods to be called to see if taints should be added
     *
     * @var list<class-string<AddTaintsInterface>>
     */
    public array $add_taints_checks = [];

    /**
     * Static methods to be called to see if taints should be removed
     *
     * @var list<class-string<RemoveTaintsInterface>>
     */
    public array $remove_taints_checks = [];

    /**
     * Static methods to be called to see what taints the values going into and coming out of a call take
     *
     * @var list<class-string<AddCallTaintsInterface>>
     */
    public array $add_call_taints_checks = [];

    /**
     * Static methods to be called to see what taints the values going into and coming out of a call lose
     *
     * @var list<class-string<RemoveCallTaintsInterface>>
     */
    public array $remove_call_taints_checks = [];

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        $this->registered[] = $class;
        if ($this->registering_plugins) {
            $this->plugin_registrations[$class] = ($this->plugin_registrations[$class] ?? 0) + 1;
        }

        if (is_subclass_of($class, AfterMethodCallAnalysisInterface::class)) {
            $this->after_method_checks[] = $class;
        }

        if (is_subclass_of($class, AfterFunctionCallAnalysisInterface::class)) {
            $this->after_function_checks[] = $class;
        }

        if (is_subclass_of($class, AfterEveryFunctionCallAnalysisInterface::class)) {
            $this->after_every_function_checks[] = $class;
        }

        if (is_subclass_of($class, BeforeExpressionAnalysisInterface::class)) {
            $this->before_expression_checks[] = $class;
        }

        if (is_subclass_of($class, AfterExpressionAnalysisInterface::class)) {
            $this->after_expression_checks[] = $class;
        }

        if (is_subclass_of($class, BeforeStatementAnalysisInterface::class)) {
            $this->before_statement_checks[] = $class;
        }

        if (is_subclass_of($class, AfterStatementAnalysisInterface::class)) {
            $this->after_statement_checks[] = $class;
        }

        if (is_subclass_of($class, StringInterpreterInterface::class)) {
            $this->string_interpreters[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeExistenceCheckInterface::class)) {
            $this->after_classlike_exists_checks[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeAnalysisInterface::class)) {
            $this->after_classlike_checks[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeVisitInterface::class)) {
            $this->after_visit_classlikes[] = $class;
        }

        if (is_subclass_of($class, AfterCodebasePopulatedInterface::class)) {
            $this->after_codebase_populated[] = $class;
        }

        if (is_subclass_of($class, BeforeAddIssueInterface::class)) {
            $this->before_add_issue[] = $class;
        }

        if (is_subclass_of($class, AfterAnalysisInterface::class)) {
            $this->after_analysis[] = $class;
        }

        if (is_subclass_of($class, AfterFileAnalysisInterface::class)) {
            $this->after_file_checks[] = $class;
        }

        if (is_subclass_of($class, BeforeFileAnalysisInterface::class)) {
            $this->before_file_checks[] = $class;
        }

        if (is_subclass_of($class, AfterFunctionLikeAnalysisInterface::class)) {
            $this->after_functionlike_checks[] = $class;
        }

        if (is_subclass_of($class, AddTaintsInterface::class)) {
            $this->add_taints_checks[] = $class;
        }

        if (is_subclass_of($class, RemoveTaintsInterface::class)) {
            $this->remove_taints_checks[] = $class;
        }

        if (is_subclass_of($class, AddCallTaintsInterface::class)) {
            $this->add_call_taints_checks[] = $class;
        }

        if (is_subclass_of($class, RemoveCallTaintsInterface::class)) {
            $this->remove_call_taints_checks[] = $class;
        }

        if (is_subclass_of($class, ClassFilePathProviderInterface::class)) {
            $this->file_path_provider_interface[] = $class;
        }

        if (!$this->registering_plugins && $this->late_registration_listener !== null) {
            ($this->late_registration_listener)();
        }
    }

    /**
     * Calls the listener when a class is registered other than by registering the plugins
     *
     * @param Closure(): void $listener
     * @psalm-external-mutation-free
     */
    public function onLateRegistration(Closure $listener): void
    {
        $this->late_registration_listener = $listener;
    }

    /**
     * The classes registerClass() was given, then the classes of each kind of hook, which callers can also add to
     * directly
     *
     * @return list<list<class-string>>
     * @psalm-mutation-free
     */
    public function getHookClasses(): array
    {
        return [
            $this->registered,
            $this->after_method_checks,
            $this->after_function_checks,
            $this->after_every_function_checks,
            $this->before_expression_checks,
            $this->after_expression_checks,
            $this->before_statement_checks,
            $this->after_statement_checks,
            $this->string_interpreters,
            $this->after_classlike_exists_checks,
            $this->after_classlike_checks,
            $this->after_visit_classlikes,
            $this->after_codebase_populated,
            $this->before_add_issue,
            $this->after_analysis,
            $this->after_file_checks,
            $this->before_file_checks,
            $this->after_functionlike_checks,
            $this->add_taints_checks,
            $this->remove_taints_checks,
            $this->add_call_taints_checks,
            $this->remove_call_taints_checks,
            $this->file_path_provider_interface,
        ];
    }

    /**
     * Starts registering the plugins: the classes the previous registration of the plugins added are removed, and
     * every other hook stays
     *
     * @psalm-external-mutation-free
     */
    public function startPluginRegistration(): void
    {
        $remove = $this->plugin_registrations;
        $this->plugin_registrations = [];
        $this->registering_plugins = true;
        if ($remove === []) {
            return;
        }

        $this->registered = self::withoutLast($this->registered, $remove);
        $this->after_method_checks = self::withoutLast($this->after_method_checks, $remove);
        $this->after_function_checks = self::withoutLast($this->after_function_checks, $remove);
        $this->after_every_function_checks = self::withoutLast($this->after_every_function_checks, $remove);
        $this->before_expression_checks = self::withoutLast($this->before_expression_checks, $remove);
        $this->after_expression_checks = self::withoutLast($this->after_expression_checks, $remove);
        $this->before_statement_checks = self::withoutLast($this->before_statement_checks, $remove);
        $this->after_statement_checks = self::withoutLast($this->after_statement_checks, $remove);
        $this->string_interpreters = self::withoutLast($this->string_interpreters, $remove);
        $this->after_classlike_exists_checks = self::withoutLast($this->after_classlike_exists_checks, $remove);
        $this->after_classlike_checks = self::withoutLast($this->after_classlike_checks, $remove);
        $this->after_visit_classlikes = self::withoutLast($this->after_visit_classlikes, $remove);
        $this->after_codebase_populated = self::withoutLast($this->after_codebase_populated, $remove);
        $this->before_add_issue = self::withoutLast($this->before_add_issue, $remove);
        $this->after_analysis = self::withoutLast($this->after_analysis, $remove);
        $this->after_file_checks = self::withoutLast($this->after_file_checks, $remove);
        $this->before_file_checks = self::withoutLast($this->before_file_checks, $remove);
        $this->after_functionlike_checks = self::withoutLast($this->after_functionlike_checks, $remove);
        $this->add_taints_checks = self::withoutLast($this->add_taints_checks, $remove);
        $this->remove_taints_checks = self::withoutLast($this->remove_taints_checks, $remove);
        $this->add_call_taints_checks = self::withoutLast($this->add_call_taints_checks, $remove);
        $this->remove_call_taints_checks = self::withoutLast($this->remove_call_taints_checks, $remove);
        $this->file_path_provider_interface = self::withoutLast($this->file_path_provider_interface, $remove);
    }

    /** @psalm-external-mutation-free */
    public function endPluginRegistration(): void
    {
        $this->registering_plugins = false;
    }

    /**
     * The classes without the last occurrences of each class to remove, as many as there are to remove
     *
     * @template T of string
     * @param list<T> $classes
     * @param array<string, int> $remove
     * @return list<T>
     * @psalm-pure
     */
    private static function withoutLast(array $classes, array $remove): array
    {
        for ($i = count($classes) - 1; $i >= 0; --$i) {
            $class = $classes[$i];
            if (($remove[$class] ?? 0) > 0) {
                --$remove[$class];
                unset($classes[$i]);
            }
        }

        return array_values($classes);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasAfterMethodCallAnalysisHandlers(): bool
    {
        return count($this->after_method_checks) > 0;
    }

    public function dispatchAfterMethodCallAnalysis(AfterMethodCallAnalysisEvent $event): void
    {
        foreach ($this->after_method_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterMethodCallAnalysis'],
                        $event,
                        $handler,
                        'AfterMethodCallAnalysis',
                    );
                } else {
                    $handler::afterMethodCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterMethodCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
    {
        foreach ($this->after_function_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterFunctionCallAnalysis'],
                        $event,
                        $handler,
                        'AfterFunctionCallAnalysis',
                    );
                } else {
                    $handler::afterFunctionCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFunctionCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
    {
        foreach ($this->after_every_function_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterEveryFunctionCallAnalysis'],
                        $event,
                        $handler,
                        'AfterEveryFunctionCallAnalysis',
                    );
                } else {
                    $handler::afterEveryFunctionCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterEveryFunctionCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchBeforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
    {
        foreach ($this->before_expression_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'beforeExpressionAnalysis'],
                        $event,
                        $handler,
                        'BeforeExpressionAnalysis',
                    )
                    : $handler::beforeExpressionAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeExpressionAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAfterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        foreach ($this->after_expression_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterExpressionAnalysis'],
                        $event,
                        $handler,
                        'AfterExpressionAnalysis',
                    )
                    : $handler::afterExpressionAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterExpressionAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchBeforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?bool
    {
        foreach ($this->before_statement_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'beforeStatementAnalysis'],
                        $event,
                        $handler,
                        'BeforeStatementAnalysis',
                    )
                    : $handler::beforeStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeStatementAnalysisInterface::class, $handler);
                throw $e;
            }
        }
        return null;
    }

    public function dispatchAfterStatementAnalysis(AfterStatementAnalysisEvent $event): ?bool
    {
        foreach ($this->after_statement_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterStatementAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterStatementAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchStringInterpreter(StringInterpreterEvent $event): ?TLiteralString
    {
        foreach ($this->string_interpreters as $handler) {
            try {
                if ($type = Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'getTypeFromValue'], $event, $handler, 'StringInterpreter')
                    : $handler::getTypeFromValue($event)
                ) {
                    return $type;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, StringInterpreterInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAfterClassLikeExistenceCheck(AfterClassLikeExistenceCheckEvent $event): void
    {
        foreach ($this->after_classlike_exists_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterClassLikeExistenceCheck'],
                        $event,
                        $handler,
                        'AfterClassLikeExistenceCheck',
                    );
                } else {
                    $handler::afterClassLikeExistenceCheck($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeExistenceCheckInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterClassLikeAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
    {
        foreach ($this->after_classlike_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterClassLikeAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAfterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        foreach ($this->after_visit_classlikes as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterClassLikeVisit'], $event, $handler, 'AfterClassLikeVisit');
                } else {
                    $handler::afterClassLikeVisit($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeVisitInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
    {
        foreach ($this->after_codebase_populated as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterCodebasePopulated'],
                        $event,
                        $handler,
                        'AfterCodebasePopulated',
                    );
                } else {
                    $handler::afterCodebasePopulated($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterCodebasePopulatedInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchBeforeAddIssue(BeforeAddIssueEvent $event): ?bool
    {
        foreach ($this->before_add_issue as $handler) {
            try {
                $result = Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'beforeAddIssue'], $event, $handler, 'BeforeAddIssue')
                    : $handler::beforeAddIssue($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeAddIssueInterface::class, $handler);
                throw $e;
            }
            if (is_bool($result)) {
                return $result;
            }
        }
        return null;
    }

    public function dispatchAfterAnalysis(AfterAnalysisEvent $event): void
    {
        foreach ($this->after_analysis as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterAnalysis'], $event, $handler, 'AfterAnalysis');
                } else {
                    $handler::afterAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterFileAnalysis(AfterFileAnalysisEvent $event): void
    {
        foreach ($this->after_file_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterAnalyzeFile'], $event, $handler, 'AfterFileAnalysis');
                } else {
                    $handler::afterAnalyzeFile($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFileAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchBeforeFileAnalysis(BeforeFileAnalysisEvent $event): void
    {
        foreach ($this->before_file_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'beforeAnalyzeFile'], $event, $handler, 'BeforeFileAnalysis');
                } else {
                    $handler::beforeAnalyzeFile($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeFileAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterFunctionLikeAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
    {
        foreach ($this->after_functionlike_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterFunctionLikeAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFunctionLikeAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAddTaints(AddRemoveTaintsEvent $event): int
    {
        $added_taints = 0;

        foreach ($this->add_taints_checks as $handler) {
            try {
                $added_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'addTaints'], $event, $handler, 'AddTaints')
                    : $handler::addTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AddTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return $added_taints;
    }

    public function dispatchRemoveTaints(AddRemoveTaintsEvent $event): int
    {
        $removed_taints = 0;

        foreach ($this->remove_taints_checks as $handler) {
            try {
                $removed_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'removeTaints'], $event, $handler, 'RemoveTaints')
                    : $handler::removeTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, RemoveTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return $removed_taints;
    }

    /**
     * The taints the handlers add to and remove from a value going into or coming out of a call
     *
     * @return array{int, int} added, removed
     */
    public function dispatchAddRemoveCallTaints(AddRemoveCallTaintsEvent $event): array
    {
        $added_taints = 0;
        foreach ($this->add_call_taints_checks as $handler) {
            try {
                $added_taints |= $handler::addCallTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AddCallTaintsInterface::class, $handler);
                throw $e;
            }
        }

        $removed_taints = 0;
        foreach ($this->remove_call_taints_checks as $handler) {
            try {
                $removed_taints |= $handler::removeCallTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, RemoveCallTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return [$added_taints, $removed_taints];
    }
}
