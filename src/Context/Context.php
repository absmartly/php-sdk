<?php

namespace ABSmartly\SDK\Context;

use ABSmartly\SDK\Assignment;
use ABSmartly\SDK\AudienceMatcher;
use ABSmartly\SDK\Exception\InvalidArgumentException;
use ABSmartly\SDK\Exception\LogicException;
use ABSmartly\SDK\Exception\RuntimeException;
use ABSmartly\SDK\Experiment;
use ABSmartly\SDK\ExperimentVariables;
use ABSmartly\SDK\Exposure;
use ABSmartly\SDK\GoalAchievement;
use ABSmartly\SDK\PublishEvent;
use ABSmartly\SDK\SDK;
use ABSmartly\SDK\Switchback\SwitchbackAssigner;
use ABSmartly\SDK\Switchback\SwitchbackAttributePath;
use ABSmartly\SDK\Switchback\SwitchbackServing;
use ABSmartly\SDK\Switchback\SwitchbackSlot;
use ABSmartly\SDK\Switchback\SwitchbackSources;
use ABSmartly\SDK\Utils;
use ABSmartly\SDK\VariableParser;
use ABSmartly\SDK\VariantAssigner;

use Closure;
use Exception;
use JsonException;
use Throwable;

use function array_intersect_key;
use function array_replace;
use function array_slice;
use function array_splice;
use function array_values;
use function count;
use function get_object_vars;
use function gettype;
use function hash;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function sort;
use function microtime;
use function min;
use function property_exists;
use function spl_object_id;
use function sprintf;
use function strpos;
use function trim;

use const JSON_THROW_ON_ERROR;

class Context {

	private SDK $sdk;

	private ContextEventHandler $eventHandler;
	private ContextEventLogger $eventLogger;
	private ContextDataProvider $dataProvider;
	private VariableParser $variableParser;
	private AudienceMatcher $audienceMatcher;

	private array $units = [];
	private bool $failed = false;

	private ?ContextData $data = null;

	private array $index = [];
	private array $indexVariables = [];


	private array $hashedUnits;
	private array $assigners = [];
	private array $assignmentCache;

	private array $exposures = [];
	/**
	 * Assignment that produced each queued exposure, aligned by index with $exposures. Used to clear the
	 * assignment's cached `exposed` flag if its exposure is dropped by queue-cap eviction, so a later read can
	 * re-queue it. Kept separate from the Exposure so it never reaches the published payload.
	 */
	private array $exposureAssignments = [];
	/** The exposures of the early switchback batch being sent, by object id; a nested publish leaves them queued. */
	private array $inFlightExposures = [];
	/** A close() requested from a callback during a switchback publish, completed by that publish (or a later one). */
	private bool $closeDeferred = false;
	private bool $notifyingClose = false;
	private bool $nestedCloseRequested = false;
	private bool $closeNotified = false;
	/** A switchback publish is running: nested publish()/close() calls leave the drain and its completion to it. */
	private bool $switchbackPublishing = false;
	private bool $mainBatchPublishing = false;
	private bool $publishDeferred;
	private array $deferredEvents = [];
	private array $preparedGoals = [];
	private bool $retryFirst = false;
	private bool $goalTurn = false;
	private ?int $recoveryAttempts = null;
	private bool $switchbackPublishFailed = false;
	private array $achievements = [];

	private array $attributes = [];
	private array $overrides = [];
	private array $cassignments = [];

	private int $pendingCount = 0;
	private bool $closed = false;
	private bool $finalizing = false;
	private bool $ready;
	private int $attrsSeq = 0;
	private ?array $evaluationAttributes = null;
	private int $evaluationAttributesSeq = -1;
	/** @var array<string, string> */
	private array $ruleKeys = [];
	/** @var array<string, array|null> null when the rules JSON is invalid. */
	private array $parsedRules = [];
	/** @var array<string, object[]> Each covered experiment's holdouts, unique and sorted by id. */
	private array $experimentHoldouts = [];
	/** Whether any assignment may carry holdouts: set once some installed data covered an experiment. */
	private bool $hasHoldouts = false;
	/**
	 * @var array<int, Assignment> Holdout arms, by spl_object_id(), whose exposure the retained-event cap dropped while
	 * they were the cached arm, and that are not queued again yet. Exposed assignments re-check their holdout arms only
	 * while one is outstanding, not on every read.
	 */
	private array $droppedHoldoutArms = [];
	/**
	 * @var array<string, Assignment> Holdout arms by "<holdout id>:<unit type>", kept across refreshes and reused
	 * while the holdout's iteration is unchanged, so a same-iteration seed or split edit never re-randomizes a unit.
	 */
	private array $holdoutAssignmentCache = [];
	/**
	 * @var array<string, true> Experiments whose decision is being made. A nested read from a callback (an audience
	 * getter) builds its own decision rather than serving or exposing the unfinished one.
	 */
	private array $deciding = [];
	/**
	 * @var array<string, true> Experiments whose decision is already being made again because a callback installed new
	 * data during it. A further install during that one serves the nested decision rather than revalidating again, so a
	 * callback that refreshes on every read can't recurse without bound.
	 */
	private array $revalidating = [];
	/** Counts data installs, so a decision can tell whether a callback installed new data after another was made. */
	private int $installs = 0;
	/**
	 * @var array<string, array{0: Assignment, 1: int}> Latest completed decision and the install count it was read on,
	 * by experiment. A nested read followed by a refresh must be distinguished from a refresh followed by that read.
	 */
	private array $decidedOn = [];
	/** Set while the first load installs experiments, so a callback's refresh() can't be overwritten by the rest of it. */
	private bool $firstLoadInProgress = false;
	private ?Throwable $readyError = null;
	/** @var array<string, SwitchbackSources> The installed switchback experiments, by name. Empty without switchbacks. */
	private array $switchbackSources = [];
	/**
	 * @var array<string, array{generation: int, periods: int[]}> Each switchback experiment's cached slots: the
	 * generation they were resolved under and their period indices (at most SWITCHBACK_RETAINED_PERIODS), besides the
	 * bare-name slot shared by pre-start, unservable and legacy resolutions.
	 */
	private array $switchbackEpochs = [];
	/**
	 * Whether any installed data had a switchback: until then no read consults the switchback state. A performance guard
	 * only (two isset() calls per cached unit read, ~4% with opcache): both branches it skips find nothing without it.
	 */
	private bool $hasSwitchbacks = false;
	/** Source of SwitchbackSources::$generation. */
	private int $switchbackGenerationCounter = 0;
	/** @var Closure(): int|null Test seam for getTime(); null reads the system clock. */
	private static ?Closure $clock = null;

	private const SWITCHBACK_RETAINED_PERIODS = 2;
	private const SWITCHBACK_KEY_SEPARATOR = "\x1f";
	/** The publish passes of one switchback publish: its queue, then the work callbacks queued during it. */
	private const SWITCHBACK_PUBLISH_PASSES = 2;

	/**
	 * Upper bound on the number of exposures and goals retained after a failed publish. When a long-lived worker
	 * holds one context through a collector outage, this stops the retry queue (and each published batch) from
	 * growing without limit: the oldest events are dropped and an Error event is logged. 0 means no cap.
	 */
	public int $maxRetainedEvents = 10000;

	public function isReady(): bool {
		return $this->ready;
	}

	public function isFailed(): bool {
		return $this->failed;
	}

	public function isClosed(): bool {
		return $this->closed;
	}

	public function isFinalizing(): bool {
		return $this->finalizing && !$this->closed;
	}

	public function isFinalized(): bool {
		return $this->isClosed();
	}

	public function finalize(): void {
		$this->close();
	}

	public function readyError(): ?Throwable {
		return $this->readyError;
	}

	public function getCustomFieldKeys(): array {
		$this->checkReady();
		$keys = [];
		foreach ($this->index as $experimentVariables) {
			foreach ($experimentVariables->data->customFieldValues ?? [] as $field) {
				if (isset($field->name)) {
					$keys[$field->name] = true;
				}
			}
		}
		return array_keys($keys);
	}

	public function getCustomFieldValueType(string $experimentName, string $key): ?string {
		$this->checkReady();
		$experiment = $this->getExperiment($experimentName);
		if ($experiment === null || empty($experiment->data->customFieldValues)) {
			return null;
		}

		foreach ($experiment->data->customFieldValues as $field) {
			if (isset($field->name) && $field->name === $key) {
				return $field->type ?? null;
			}
		}

		return null;
	}

	public function pending(): int {
		return $this->pendingCount;
	}

	public static function getTime(): int {
		if (self::$clock !== null) {
			return (self::$clock)();
		}
		return (int) (microtime(true) * 1000);
	}

	private function __construct(SDK $sdk, ContextConfig $contextConfig, ContextDataProvider $dataProvider, ?ContextData $contextData = null, bool $pending = false) {
		$this->sdk = $sdk;
		$this->dataProvider = $dataProvider;
		$this->setUnits($contextConfig->getUnits());
		$this->setOverrides($contextConfig->getOverrides());
		$this->setCustomAssignments($contextConfig->getCustomAssignments());
		$this->setAttributes($contextConfig->getAttributes());

		if ($logger = $contextConfig->getEventLogger()) {
			$this->setEventLogger($logger);
		}

		$this->audienceMatcher = new AudienceMatcher();
		$this->variableParser = new VariableParser();

		if ($pending) {
			$this->ready = false;
			return;
		}

		try {
			$this->ready = true;
			if (!$contextData) {
				$data = $this->dataProvider->getContextData();
			}
			else {
				$data = $contextData;
			}

			$this->setData($data, true);
			$this->logEvent(ContextEventLoggerEvent::Ready, $data);
		}
		catch (Exception $exception) {
			$this->setDataFailed($exception);
			$this->logError($exception);
		}
	}

	private function setEventLogger(ContextEventLogger $eventLogger): Context {
		$this->eventLogger = $eventLogger;
		return $this;
	}

	private function setEventHandler(ContextEventHandler $eventHandler): Context {
		$this->eventHandler = $eventHandler;
		return $this;
	}

	/**
	 * Indexes $data. The initial load ($initial) installs each experiment as it goes, as in 1.1.0, so an Error callback
	 * for a malformed experiment reads the experiments loaded before it. A refresh builds the indexes aside and installs
	 * them only once all of the data is processed, so that callback still reads the previous data (or none, on a pending
	 * context), and a failure (or a logger that throws) leaves the previous data and its decisions in use.
	 */
	private function setData(ContextData $data, bool $initial = false): void {
		// Restored, not cleared, so a nested initial load from a callback leaves the outer one's flag set.
		$wasInProgress = $this->firstLoadInProgress;
		$this->firstLoadInProgress = $wasInProgress || $initial;
		try {
			$this->indexData($data, $initial);
		}
		finally {
			$this->firstLoadInProgress = $wasInProgress;
		}
	}

	private function indexData(ContextData $data, bool $initial): void {
		$index = [];
		$indexVariables = [];
		$ruleKeys = [];
		$experimentHoldouts = [];
		$hasHoldouts = $this->hasHoldouts;
		if ($initial) {
			$this->data = $data;
			$this->index = &$index;
			$this->indexVariables = &$indexVariables;
			$this->ruleKeys = &$ruleKeys;
			$this->parsedRules = [];
			$this->experimentHoldouts = &$experimentHoldouts;
			$this->hasHoldouts = &$hasHoldouts;
		}
		$holdoutsById = [];
		$environment = $this->sdk->getClient()->getEnvironment();

		$holdouts = property_exists($data, 'holdouts') && is_array($data->holdouts) ? $data->holdouts : [];
		foreach ($holdouts as $holdout) {
			if (($servable = self::servableHoldout($holdout)) !== null) {
				$holdoutsById[$servable->id] = $servable;
			}
		}

		foreach ($data->experiments as $experiment) {
			$experimentVariables = new ExperimentVariables();
			$variableKeys = [];
			try {
				$experimentVariables->data = new Experiment($experiment);
				$experimentVariables->variables = [];

				foreach ($experiment->variants as $variant) {
					$parsed = empty($variant->config) ? null : $this->variableParser->parse($experiment->name, $variant->config);
					if (!$parsed) {
						$experimentVariables->variables[] = (object) [];
						continue;
					}

					foreach (get_object_vars($parsed) as $key => $val) {
						$variableKeys[] = $key;
					}
					$experimentVariables->variables[] = $parsed;
				}
			}
			catch (RuntimeException | JsonException | \TypeError $exception) {
				// Logged unchanged: v1.0.3 reported a malformed audience as this same JsonException.
				$this->logError($exception);
				continue;
			}

			foreach ($variableKeys as $key) {
				self::addVariableExperiment($indexVariables, $key, $experimentVariables);
			}
			$index[$experiment->name] = $experimentVariables;
			if ($experimentVariables->data->assignmentRules !== null) {
				$ruleKeys[$experiment->name] = $experimentVariables->data->assignmentRules . ':' . $environment;
			}
			if (($experimentVariables->data->randomizationType ?? null) === 'switchback') {
				// The initial load exposes each experiment as it goes, so a callback for a later malformed one must read
				// this one as a switchback. A refresh installs its sources only once all of the data is processed.
				if ($initial) {
					$this->installSwitchback($experiment->name, $experimentVariables->data, $this->switchbackSources[$experiment->name] ?? null);
				}
				continue;
			}
			$holdoutIds = null;
			try {
				$holdoutIds = $experimentVariables->data->holdoutIds;
			}
			catch (\Error $exception) {
			}
			if (is_array($holdoutIds) && $holdoutIds !== [] && $holdoutsById !== []) {
				$holdouts = [];
				foreach ($holdoutIds as $holdoutId) {
					if (isset($holdoutsById[$holdoutId])) {
						$holdouts[$holdoutId] = $holdoutsById[$holdoutId];
					}
				}
				if ($holdouts !== []) {
					ksort($holdouts);
					$experimentHoldouts[$experiment->name] = array_values($holdouts);
					$hasHoldouts = true;
				}
			}
		}

		$hasHoldouts = $hasHoldouts || $this->hasHoldouts;
		++$this->installs;
		unset($this->index, $this->indexVariables, $this->ruleKeys, $this->experimentHoldouts, $this->hasHoldouts);
		$this->data = $data;
		$this->index = $index;
		$this->indexVariables = $indexVariables;
		$this->ruleKeys = $ruleKeys;
		$this->parsedRules = [];
		$this->experimentHoldouts = $experimentHoldouts;
		$this->hasHoldouts = $hasHoldouts;
		$previousSwitchbacks = $this->switchbackSources;
		$this->switchbackSources = [];
		foreach ($index as $name => $variables) {
			if (($variables->data->randomizationType ?? null) === 'switchback') {
				$this->installSwitchback($name, $variables->data, $previousSwitchbacks[$name] ?? null);
			}
		}

		// Only an exposed cached assignment can queue a dropped arm again (a new assignment queues its arms anyway), so a
		// mark whose arm no cached assignment pins any more is forgotten.
		if ($this->droppedHoldoutArms !== []) {
			$pinned = [];
			foreach ($this->assignmentCache ?? [] as $assignment) {
				foreach ($assignment->holdoutAssignments ?? [] as $arm) {
					if ($arm !== null) {
						$pinned[spl_object_id($arm)] = true;
					}
				}
			}
			$this->droppedHoldoutArms = array_intersect_key($this->droppedHoldoutArms, $pinned);
		}
	}

	/**
	 * Indexes a switchback's cluster sources and gives it a generation: the previous one while its switchback identity
	 * is unchanged, otherwise a fresh one, so the next resolution drops every slot of the old epoch. The identity is the
	 * id, the iteration, the ordered cluster map, the allow-list, startAt, periodMs and the design, plus unitType when
	 * either side takes the legacy path. Seed, split and the analysis-only fields are left out.
	 */
	private function installSwitchback(string $name, Experiment $experiment, ?SwitchbackSources $previous): void {
		$sources = new SwitchbackSources($experiment);
		$sources->generation = $previous !== null
			&& $previous->id === $experiment->id
			&& $previous->iteration === $experiment->iteration
			&& $previous->config === $sources->config
			&& (($previous->paths !== null && $sources->paths !== null) || $previous->unitType === $experiment->unitType)
			? $previous->generation
			: ++$this->switchbackGenerationCounter;
		$this->switchbackSources[$name] = $sources;
		$this->hasSwitchbacks = true;
	}

	/**
	 * A holdout entry is used only when it has the fields its arm is drawn from and a non-empty numeric split, as in
	 * JS (`holdout.split && holdout.split.length > 0`); anything else gives null, so experiments it would have
	 * covered assign normally. Integral floats (`11.0`) count as integers, since JS can't tell them apart. The result
	 * is a plain copy the SDK owns, so a provider's typed or readonly properties never constrain it and the caller's
	 * object is never changed. Unknown fields are ignored.
	 */
	private static function servableHoldout($holdout): ?object {
		if (!is_object($holdout)) {
			return null;
		}

		$servable = [];
		foreach (['id', 'iteration', 'seedHi', 'seedLo'] as $field) {
			$value = isset($holdout->{$field}) ? Utils::integralValue($holdout->{$field}) : null;
			if ($value === null) {
				return null;
			}
			$servable[$field] = $value;
		}

		if (!isset($holdout->name, $holdout->split) || !is_string($holdout->name) || !is_array($holdout->split)
			|| $holdout->split === []) {
			return null;
		}

		foreach ($holdout->split as $value) {
			if (!is_int($value) && !is_float($value)) {
				return null;
			}
		}

		$servable['name'] = $holdout->name;
		$servable['split'] = $holdout->split;
		return (object) $servable;
	}

	/**
	 * Indexes $experimentVariables under $key, keeping the per-key list sorted and unique by experiment id, as the
	 * JS SDK does (insertUniqueSorted by data->id), so resolveVariableValue visits the candidates by ascending id.
	 */
	private static function addVariableExperiment(array &$indexVariables, string $key, ExperimentVariables $experimentVariables): void {
		if (!isset($indexVariables[$key])) {
			$indexVariables[$key] = [$experimentVariables];
			return;
		}

		$list = $indexVariables[$key];
		$id = $experimentVariables->data->id;
		$insertAt = count($list);
		foreach ($list as $i => $existing) {
			if ($existing->data->id === $id) {
				return;
			}
			if ($id < $existing->data->id) {
				$insertAt = $i;
				break;
			}
		}

		array_splice($list, $insertAt, 0, [$experimentVariables]);
		$indexVariables[$key] = $list;
	}

	private function setDataFailed(?Throwable $exception = null): void {
		$this->indexVariables = [];
		$this->index = [];
		$this->experimentHoldouts = [];
		$this->switchbackSources = [];
		$this->data = new ContextData();
		$this->failed = true;
		$this->ready = true;
		$this->readyError = $exception;
	}

	public static function createFromContextConfig(SDK $sdk, ContextConfig $contextConfig, ContextDataProvider $dataProvider, ContextEventHandler $handler, ?ContextData $contextData = null): Context {
		$context = new Context($sdk, $contextConfig, $dataProvider, $contextData);
		$context->setEventHandler($handler);

		return $context;
	}

	public static function createPending(SDK $sdk, ContextConfig $contextConfig, ContextDataProvider $dataProvider, ContextEventHandler $handler): Context {
		$context = new Context($sdk, $contextConfig, $dataProvider, null, true);
		$context->setEventHandler($handler);

		return $context;
	}

	public function setContextDataFailed(Throwable $error): void {
		if ($this->ready) {
			return;
		}

		$this->setDataFailed($error);
		$this->logError($error);
	}

	public function setContextData(ContextData $contextData): void {
		if ($this->ready) {
			return;
		}

		try {
			$this->setData($contextData, true);
			$this->failed = false;
			$this->ready = true;
			$this->logEvent(ContextEventLoggerEvent::Ready, $contextData);
		} catch (Throwable $exception) {
			$this->setDataFailed($exception);
			$this->logError($exception);
		}
	}

	/**
	 * Mirrors the JS SDK `_checkReady(expectNotFinalized)`: reads throw before
	 * the context is ready and, unless $expectNotFinalized is false, after it
	 * has been finalized.
	 */
	private function checkReady(bool $expectNotFinalized = true): void {
		if (!$this->isReady()) {
			throw new LogicException('ABSmartly Context is not yet ready');
		}

		if ($expectNotFinalized) {
			$this->checkNotClosed();
		}
	}

	public function getExperiment(string $experimentName): ?ExperimentVariables {
		return $this->index[$experimentName] ?? null;
	}

	public function getExperiments(): array {
		$this->checkReady(false);
		$return = [];
		foreach ($this->index as $experimentVariables) {
			$return[] = $experimentVariables->data->name;
		}

		return $return;
	}

	public function customFieldValue(string $experimentName, string $fieldName) {
		$this->checkReady(false);
		$experiment = $this->getExperiment($experimentName);
		if ($experiment === null || empty($experiment->data->customFieldValues)) {
			return null;
		}

		$field = null;
		foreach ($experiment->data->customFieldValues as $candidate) {
			if (isset($candidate->name) && $candidate->name === $fieldName) {
				$field = $candidate;
				break;
			}
		}

		if ($field === null || !isset($field->value)) {
			return null;
		}

		$value = $field->value;
		$type = $field->type ?? null;

		if ($type === 'json' && is_string($value)) {
			return $this->decodeCustomFieldJson($value, $experimentName, $fieldName);
		}

		if ($type === 'number' && is_string($value)) {
			if (strpos($value, '.') !== false) {
				return (float) $value;
			}
			return (int) $value;
		}

		if (strpos($type ?? '', 'boolean') === 0 && is_string($value)) {
			return $value === 'true' || $value === '1';
		}

		return $value;
	}

	private function decodeCustomFieldJson(string $json, string $experimentName, string $fieldName) {
		try {
			return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		}
		catch (JsonException $exception) {
			$this->logError(new InvalidArgumentException(
				sprintf('Failed to parse JSON custom field value "%s" for experiment "%s": %s', $fieldName, $experimentName, $exception->getMessage()),
				0,
				$exception
			));
			return null;
		}
	}

	private function audienceMatches(Experiment $experiment, Assignment $assignment): bool {
		if ($experiment->audience === null && $experiment->assignmentRules === null && $assignment->ruleKey === '') {
			// Nothing here depends on attributes.
			return true;
		}

		$ruleKey = $this->ruleKey($experiment);

		$ruleKeyChanged = $ruleKey !== $assignment->ruleKey;

		if ($ruleKeyChanged && $ruleKey === '' && ($assignment->ruleVariant !== null || $assignment->ruleOverride)) {
			return false;
		}

		if ($this->attrsSeq > $assignment->attrsSeq || $ruleKeyChanged) {
			if ($ruleKey !== '') {
				// An exposed split resolved without its unit keeps resolving as if the unit were still missing, so a
				// unit set afterwards cannot switch the variant the user already saw.
				$rule = $this->resolveRule($experiment, $assignment->isUnitPinnedMissing);
				$ruleVariant = $rule['variant'] ?? null;
				if ($ruleVariant !== $assignment->ruleVariant) {
					return false;
				}

				$assignment->isRuleMissingUnit = $rule['isMissingUnit'] ?? false;
				$assignment->isUnitPinnedMissing = $assignment->isUnitPinnedMissing
					|| ($assignment->exposed && $assignment->isRuleMissingUnit);
			}

			// A suppressed assignment never evaluated its audience, so an attribute change cannot make it stale.
			if (!$assignment->ruleOverride && !$assignment->suppressed
				&& !empty($experiment->audience) && !empty((array) $experiment->audience)) {
				$result = $this->audienceMatcher->evaluate($experiment->audience, $this->getEvaluationAttributes());
				$newAudienceMismatch = $result !== null ? !$result : $assignment->audienceMismatch;

				if ($newAudienceMismatch !== $assignment->audienceMismatch) {
					return false;
				}
			}

			$assignment->ruleKey = $ruleKey;
			$assignment->attrsSeq = $this->attrsSeq;
		}
		return true;
	}

	/**
	 * Identifies the assignment rules a cached assignment was resolved against: the rules JSON and the environment
	 * they were matched in, or '' when the experiment has none. Built once per data install, so an unchanged read
	 * compares the same string rather than building and comparing a copy of the rules.
	 */
	private function ruleKey(Experiment $experiment): string {
		return $this->ruleKeys[$experiment->name] ?? '';
	}

	/**
	 * Resolves the first matching assignment rule to a variant, as the JavaScript SDK's _resolveRule. A split rule
	 * matched without its unit gives the full-on variant and is flagged for re-resolution once the unit is set.
	 *
	 * @return array{variant: int, isMissingUnit: bool}|null
	 */
	private function resolveRule(Experiment $experiment, bool $isUnitPinnedMissing, ?string $unitType = null): ?array {
		if ($experiment->assignmentRules === null) {
			return null;
		}

		if (($this->index[$experiment->name]->data ?? null) !== $experiment) {
			$rules = $this->audienceMatcher->parseRules($experiment->assignmentRules);
		}
		else {
			if (!array_key_exists($experiment->name, $this->parsedRules)) {
				$this->parsedRules[$experiment->name] = $this->audienceMatcher->parseRules($experiment->assignmentRules);
			}
			$rules = $this->parsedRules[$experiment->name];
		}
		if (empty($rules)) {
			return null;
		}

		$environment = $this->sdk->getClient()->getEnvironment();
		$action = $this->audienceMatcher->evaluateParsedRules(
			$rules,
			$environment !== '' ? $environment : null,
			$this->getEvaluationAttributes()
		);
		if ($action === null) {
			return null;
		}

		$variantCount = count($experiment->variants);
		if (isset($action['variant'])) {
			$isInBounds = $action['variant'] >= 0 && $action['variant'] < $variantCount;
			return $isInBounds ? ['variant' => $action['variant'], 'isMissingUnit' => false] : null;
		}

		if (count($action['split']) !== $variantCount) {
			return null;
		}

		$unitType = $unitType ?? $experiment->unitType;
		$uid = $isUnitPinnedMissing ? null : ($this->units[$unitType] ?? null);
		if ($uid === null) {
			return ['variant' => $experiment->fullOnVariant, 'isMissingUnit' => true];
		}

		$variant = ($experiment->randomizationType ?? null) === 'switchback'
			? SwitchbackAssigner::assignUnit($uid, $action['split'], $experiment->seedHi, $experiment->seedLo)
			: $this->getVariantAssigner($unitType, $uid)->assign($action['split'], $experiment->seedHi, $experiment->seedLo);
		return [
			'variant' => $variant,
			'isMissingUnit' => false,
		];
	}

	/**
	 * Whether the cached assignment pins variant 0 independently of the custom variant, so an unchanged read
	 * can reuse it (and its exposure dedup) until a trigger rebuilds it: a strict audience exclusion (rebuilt
	 * by audienceMatches() when attributes change) or a missing unit (rebuilt once the unit is set). Full-on
	 * and not-eligible assignments are NOT pinned here: like JS, they are only reused when the custom variant
	 * equals the assigned variant, so a differing custom variant is detected as stale and re-exposed.
	 */
	private function customAssignmentIgnored(Assignment $assignment, $experiment): bool {
		// A strict audience exclusion is never assigned; attribute changes are still re-checked by audienceMatches().
		if ($assignment->audienceMismatch && !empty($experiment->data->audienceStrict)) {
			return true;
		}
		if (!$assignment->assigned) {
			// Missing unit: nothing changes until the unit is set, then the custom assignment must be evaluated.
			return !isset($this->units[$experiment->data->unitType]);
		}
		return false;
	}

	private function initializeAssignmentState(Assignment $assignment): void {
		foreach (['served' => false, 'suppressed' => false, 'holdouts' => null, 'holdoutAssignments' => null,
			'holdoutArmCount' => 0] as $name => $value) {
			if (!(property_exists($assignment, $name) && (new \ReflectionProperty($assignment, $name))->isInitialized($assignment))) {
				try { $assignment->{$name} = $value; } catch (\TypeError $exception) { }
			}
		}
	}

	private function getAssignment(string $experimentName): Assignment {
		$experiment = $this->getExperiment($experimentName);

		if ($this->hasSwitchbacks) {
			if ($experiment !== null && isset($this->switchbackSources[$experimentName])) {
				return $this->getSwitchbackAssignment($experimentName, $experiment, $this->switchbackSources[$experimentName]);
			}
			if (isset($this->switchbackEpochs[$experimentName])) {
				$this->dropSwitchbackEpoch($experimentName);
			}
		}

		if (isset($this->assignmentCache[$experimentName]) && !isset($this->deciding[$experimentName])) {
			$assignment = $this->assignmentCache[$experimentName];
			if (array_key_exists($experimentName, $this->overrides)) {
				$override = $this->overrides[$experimentName];
				if ($assignment->overridden && $assignment->variant === $override
					&& ($experiment === null || !$this->hasHoldouts
						// A covered override is rebuilt on a unit type change so its holdout arms are drawn for the new
						// unit; an uncovered one is reused as before.
						|| (($assignment->holdouts === null || $assignment->unitType === $experiment->data->unitType)
							&& $this->holdoutSetMatches($experimentName, $assignment)))) {
					// override up-to-date
					return $assignment;
				}
			}
			else if ($experiment === null) {
				// A rule-won assignment is not "assigned" either, but its variant came from the
				// experiment's rules, so it must be rebuilt once the experiment is gone.
				if (!$assignment->assigned && !$assignment->ruleOverride
					&& (!$this->hasHoldouts || $assignment->id === 0 || $assignment->served)) {
					// previously not-running experiment
					return $assignment;
				}
			} else if (!array_key_exists($experimentName, $this->cassignments)
				|| $this->cassignments[$experimentName] === $assignment->variant
				|| $assignment->ruleOverride
				|| $assignment->suppressed
				|| $this->customAssignmentIgnored($assignment, $experiment)) {
				// A matching rule wins over a custom assignment and a suppressed one is forced to control, so a
				// custom mismatch is not staleness.
				$experimentData = $experiment->data;
				if ($experimentData->id === $assignment->id
					&& $experimentData->unitType === $assignment->unitType
					&& $experimentData->iteration === $assignment->iteration
					&& $experimentData->fullOnVariant === $assignment->fullOnVariant
					&& $experimentData->trafficSplit === $assignment->trafficSplit
					&& $this->audienceMatches($experimentData, $assignment)
					&& (!$this->hasHoldouts || $this->holdoutSetMatches($experimentName, $assignment))
					// An audience getter that set the unit evicted this assignment while it was being checked (only an
					// assignment with holdout arms is evicted for a late unit, see invalidateAssignmentsMissingUnit).
					&& (!$this->hasHoldouts || ($this->assignmentCache[$experimentName] ?? null) === $assignment)) {
					// assignment up-to-date
					return $assignment;
				}
			}

			// A nested read during the check above (an audience getter) may have cached its own decision; validate that
			// one instead of replacing it, so its exposure isn't lost or queued twice.
			if (isset($this->assignmentCache[$experimentName]) && $this->assignmentCache[$experimentName] !== $assignment) {
				return $this->revalidateNested($experimentName, $this->assignmentCache[$experimentName]);
			}
		}

		// With holdouts, a callback during the cache check above (an audience getter) may have refreshed: build from the
		// installed experiment, so it and the holdouts read below come from the same data.
		if ($this->hasHoldouts) {
			$experiment = $this->getExperiment($experimentName);
		}
		$this->assignmentCache[$experimentName] = $assignment = new Assignment();
		$this->initializeAssignmentState($assignment);
		$nested = isset($this->deciding[$experimentName]);
		$this->deciding[$experimentName] = true;
		try {
			$decided = $this->decide($experimentName, $experiment, $assignment);
			if ($nested) {
				$this->decidedOn[$experimentName] = [$decided, $this->installs];
			}
			return $decided;
		}
		catch (Throwable $exception) {
			// An aborted decision (a throwing audience getter) must not be served, or supply holdout arms, later.
			if (($this->assignmentCache[$experimentName] ?? null) === $assignment) {
				unset($this->assignmentCache[$experimentName]);
			}
			throw $exception;
		}
		finally {
			if (!$nested) {
				unset($this->deciding[$experimentName]);
			}
		}
	}

	private function revalidateNested(string $experimentName, Assignment $cached): Assignment {
		$stamp = $this->decidedOn[$experimentName] ?? null;
		$cachedOn = $stamp !== null && $stamp[0] === $cached ? $stamp[1] : -1;
		if ($cachedOn === $this->installs || isset($this->revalidating[$experimentName])) {
			return $cached;
		}
		$this->revalidating[$experimentName] = true;
		try {
			return $this->getAssignment($experimentName);
		}
		finally {
			unset($this->revalidating[$experimentName]);
		}
	}

	private function decide(string $experimentName, ?ExperimentVariables $experiment, Assignment $assignment): Assignment {

		$assignment->name = $experimentName;
		$assignment->eligible = true;

		// Resolved for overrides too, since their holdouts still fire exposures (JS _assign).
		if ($experiment !== null && isset($this->experimentHoldouts[$experimentName])) {
			$this->resolveHoldouts($assignment, $experiment->data, $this->experimentHoldouts[$experimentName]);
		}

		if (isset($this->overrides[$experimentName])) {
			if ($experiment) {
				$experimentVariables = $experiment;
				$assignment->id = $experiment->data->id;
				$assignment->unitType = $experimentVariables->data->unitType;
			}

			$assignment->overridden = true;
			$assignment->variant = $this->overrides[$experimentName];
		}
		elseif ($experiment) {
			$unitType = $experiment->data->unitType;
			$assignment->ruleKey = $this->ruleKey($experiment->data);
			$rule = $this->resolveRule($experiment->data, false);
			$assignment->ruleVariant = $rule['variant'] ?? null;
			$assignment->isRuleMissingUnit = $rule['isMissingUnit'] ?? false;

			if ($rule !== null) {
				// A matching rule is an explicit, author-specified assignment (flagged ruleOverride so it is excluded
				// from analysis): it wins over holdout suppression and the audience, traffic, full-on and custom
				// assignments.
				$assignment->variant = $rule['variant'];
				$assignment->ruleOverride = true;
			}
			elseif (!($assignment->suppressed ?? false)) {
				if (!empty($experiment->data->audience) && !empty((array) $experiment->data->audience)) {
					$result = $this->audienceMatcher->evaluate($experiment->data->audience, $this->getEvaluationAttributes());
					if (is_bool($result)) {
						$assignment->audienceMismatch = !$result;
					}
				}

				if (!empty($experiment->data->audienceStrict) && !empty($assignment->audienceMismatch)) {
					$assignment->variant = 0;
				}
				else if (empty($experiment->data->fullOnVariant)) {
					// Not a full-on experiment: assign via the traffic split only when the unit is present.
					// A missing unit leaves the assignment unassigned (control), so it never wins a variable key.
					if (($uid = $this->units[$experiment->data->unitType] ?? null) !== null) {
						$assigner = $this->getVariantAssigner($unitType, $uid);

						$eligible = $assigner->assign(
							$experiment->data->trafficSplit,
							$experiment->data->trafficSeedHi,
							$experiment->data->trafficSeedLo
						);
						if ($eligible === 1) {
							$custom = $this->cassignments[$experimentName] ?? null;
							if ($custom !== null) {
								$assignment->variant = $custom;
								$assignment->custom = true;
							}
							else {
								$assignment->variant = $assigner->assign(
									$experiment->data->split,
									$experiment->data->seedHi,
									$experiment->data->seedLo
								);
							}
						}
						else {
							$assignment->eligible = false;
							$assignment->variant = 0;
						}

						$assignment->assigned = true;
					}
				}
				else {
					$assignment->assigned = true;
					$assignment->variant = $experiment->data->fullOnVariant;
					$assignment->fullOn = true;
				}
			}

			$assignment->unitType = $unitType;
			$assignment->id = $experiment->data->id;
			$assignment->iteration = $experiment->data->iteration;
			$assignment->trafficSplit = $experiment->data->trafficSplit;
			$assignment->fullOnVariant = $experiment->data->fullOnVariant;
		}

		if (($experiment !== null) && $assignment->variant >= 0 && ($assignment->variant < count($experiment->data->variants))) {
			$assignment->variables = $experiment->variables[$assignment->variant];
		}

		// A callback during the decision (an audience getter) may have read this experiment itself: use its decision
		// (and its exposure), unless the callback installed new data after that decision was made, when it is validated
		// like any cached one, once: if a callback installs new data again during that, the nested decision is used and
		// the next read decides again. The callback may also have evicted this one, or set the unit after the holdout arms
		// were drawn without it (all arms share the experiment's unit type, and this assignment had no unit type yet for
		// setUnit() to match): decide again with the unit.
		$cached = $this->assignmentCache[$experimentName] ?? null;
		if ($cached !== null && $cached !== $assignment) {
			return $this->revalidateNested($experimentName, $cached);
		}
		if ($cached === null || ($assignment->holdoutAssignments !== null && $assignment->holdoutAssignments[0] === null
			&& isset($this->units[$experiment->data->unitType]))) {
			unset($this->assignmentCache[$experimentName]);
			return $this->getAssignment($experimentName);
		}

		$assignment->attrsSeq = $this->attrsSeq;

		return $assignment;
	}

	/**
	 * Port of java-sdk's switchback resolution (the Collector's R33 serving). The slot is the experiment's current
	 * period, or one bare-name slot before the anchor, for an unservable schedule and on the legacy path. A slot is
	 * reused while it is current; otherwise it is resolved again, keeping the serving unit and cluster key it read, so
	 * they are read once per slot. Callers must keep cluster attributes unchanged from a period's first read through its
	 * exposure and any re-queue: a change within a period is not supported, and takes effect from the next period.
	 */
	private function getSwitchbackAssignment(string $experimentName, ExperimentVariables $experiment, SwitchbackSources $sources): Assignment {
		$now = self::getTime();
		$data = $experiment->data;
		$period = null;
		if ($sources->servable && $sources->paths !== null && $now >= $data->switchbackStartAt) {
			$period = SwitchbackAssigner::floorDiv($now - $data->switchbackStartAt, $data->switchbackPeriodMs);
		}
		$cacheKey = $period === null ? $experimentName : $experimentName . self::SWITCHBACK_KEY_SEPARATOR . $period;

		$epoch = $this->switchbackEpochs[$experimentName] ?? null;
		if ($epoch !== null && $epoch['generation'] !== $sources->generation) {
			$this->dropSwitchbackEpoch($experimentName);
		}

		$cached = $this->assignmentCache[$cacheKey] ?? null;
		if ($cached !== null && ($cached->switchback ?? null) === null) {
			// A unit experiment's assignment left on the bare-name slot by a refresh.
			$cached = null;
		}
		if ($cached !== null && $this->switchbackAssignmentCurrent($experimentName, $cached, $experiment)) {
			$cached->switchback->readAt = $now;
			return $cached;
		}

		$attrsSeq = $this->attrsSeq;
		// Read with the experiment, before a cluster attribute's serializer can refresh in different rules.
		$ruleKey = $this->ruleKey($data);
		$assignment = new Assignment();
		$assignment->name = $experimentName;
		$assignment->eligible = true;
		$assignment->id = $data->id;
		$assignment->switchback = $slot = new SwitchbackSlot($period);
		$slot->custom = $this->cassignments[$experimentName] ?? null;

		$slot->readAt = $now;
		$cachedServing = $cached !== null ? $cached->switchback->serving : null;
		if ($cachedServing !== null && $cachedServing->status !== SwitchbackServing::ABSENT) {
			$serving = $cachedServing;
			$slot->units = $cached->switchback->units;
		}
		else {
			// Taken before resolving: a cluster attribute's serializer may set a unit the resolution did not see.
			$slot->units = $this->units;
			$serving = $this->resolveSwitchbackServing($data, $sources, $now);
		}
		$slot->serving = $serving;

		if (isset($this->overrides[$experimentName])) {
			// The override variant, even without a cluster; recorded under the serving unit, else the first linked type.
			$assignment->unitType = $serving->unitType ?? ($sources->paths !== null ? $sources->types[0] : $data->unitType);
			$assignment->overridden = true;
			$assignment->variant = $this->overrides[$experimentName];
		}
		else {
			$this->resolveSwitchbackVariant($assignment, $experiment, $sources, $period, $ruleKey);
		}

		if ($assignment->variant >= 0 && $assignment->variant < count($data->variants)) {
			$assignment->variables = $experiment->variables[$assignment->variant];
		}

		$nested = $this->assignmentCache[$cacheKey] ?? null;
		if ($nested !== null && $nested !== $cached && ($nested->switchback ?? null) !== null
			&& ($this->switchbackSources[$experimentName]->generation ?? null) === $sources->generation
			// The outer read's own rule snapshot, or the experiment a nested refresh installed (refresh, then read).
			&& ($this->switchbackAssignmentCurrent($experimentName, $nested, $experiment, $ruleKey)
				|| (($installed = $this->getExperiment($experimentName)) !== null && $installed !== $experiment
					&& $this->switchbackAssignmentCurrent($experimentName, $nested, $installed)))) {
			$nested->switchback->readAt = $now;
			return $nested;
		}
		$assignment->attrsSeq = $attrsSeq;
		// A refresh from a callback in the resolution started a new epoch: this read finishes on its snapshot, but its
		// slot must not take the place of the refreshed experiment's.
		if (($this->switchbackSources[$experimentName]->generation ?? null) === $sources->generation) {
			$this->assignmentCache[$cacheKey] = $assignment;
			$this->retainSwitchbackPeriod($experimentName, $sources->generation, $period);
		}

		return $assignment;
	}

	/**
	 * The precedence for an eligible cluster, in the Collector's assignExperiment order: assignment rules (a split rule
	 * randomizes over the serving unit), the audience, full-on, then, only when the schedule can be drawn now, traffic
	 * (sticky on the serving unit's hash), custom assignment and the draw over the raw cluster key. No linked unit, an
	 * ineligible cluster and a pre-start or unservable draw are silent controls that record nothing.
	 */
	private function resolveSwitchbackVariant(Assignment $assignment, ExperimentVariables $experiment, SwitchbackSources $sources, ?int $period, string $ruleKey): void {
		$data = $experiment->data;
		$slot = $assignment->switchback;
		$serving = $slot->serving;
		$assignment->ruleKey = $ruleKey;
		$assignment->iteration = $data->iteration;
		$assignment->trafficSplit = $data->trafficSplit;
		$assignment->fullOnVariant = $data->fullOnVariant;
		$assignment->variant = 0;

		if ($serving->status === SwitchbackServing::ABSENT) {
			$assignment->unitType = $sources->paths !== null ? $sources->types[0] : $data->unitType;
			$assignment->eligible = false;
			$slot->silent = true;
			return;
		}

		$unitType = $serving->unitType;
		$assignment->unitType = $unitType;
		$assignment->assigned = true;
		if ($serving->status === SwitchbackServing::INELIGIBLE) {
			$assignment->eligible = false;
			$slot->silent = true;
			return;
		}

		$rule = $this->resolveRule($data, false, $unitType);
		$assignment->ruleVariant = $rule['variant'] ?? null;
		if ($rule !== null) {
			$assignment->assigned = false;
			$assignment->ruleOverride = true;
			$assignment->variant = $rule['variant'];
			return;
		}

		if (!empty($data->audience) && !empty((array) $data->audience)) {
			$result = $this->audienceMatcher->evaluate($data->audience, $this->getEvaluationAttributes());
			if (is_bool($result)) {
				$assignment->audienceMismatch = !$result;
			}
		}
		if (!empty($data->audienceStrict) && $assignment->audienceMismatch) {
			$assignment->assigned = false;
			return;
		}
		if (!empty($data->fullOnVariant)) {
			$assignment->variant = $data->fullOnVariant;
			$assignment->fullOn = true;
			return;
		}
		if ($period === null) {
			// Pre-start or an unservable schedule: no draw, so control and no exposure.
			$assignment->eligible = false;
			$slot->silent = true;
			return;
		}

		if (SwitchbackAssigner::assignUnit($this->units[$unitType], $data->trafficSplit, $data->trafficSeedHi, $data->trafficSeedLo) !== 1) {
			// A traffic miss on an eligible cluster is recorded, as for a unit experiment.
			$assignment->eligible = false;
			return;
		}
		if ($slot->custom !== null) {
			$assignment->variant = $slot->custom;
			$assignment->custom = true;
			return;
		}

		$seed = ($data->seedHi << 32) | ($data->seedLo & 0xFFFFFFFF);
		$assignment->variant = SwitchbackAssigner::assign($serving->clusterKey, $period, $seed, count($data->split));
	}

	/**
	 * Whether a cached switchback slot still holds: the same override, or the same run, custom assignment, rule outcome
	 * and audience outcome. A grid change starts a new generation, which drops the slot before this is asked. Seed and
	 * split edits keep it, as for unit experiments.
	 */
	private function switchbackAssignmentCurrent(string $experimentName, Assignment $assignment, ExperimentVariables $experiment, ?string $ruleKey = null): bool {
		if (array_key_exists($experimentName, $this->overrides)) {
			return $assignment->overridden && $assignment->variant === $this->overrides[$experimentName];
		}
		if ($assignment->overridden) {
			return false;
		}

		$data = $experiment->data;
		if ($assignment->iteration !== $data->iteration
			|| $assignment->fullOnVariant !== $data->fullOnVariant
			|| $assignment->trafficSplit !== $data->trafficSplit) {
			return false;
		}
		// A rule-won slot never read the custom assignment.
		if (!$assignment->ruleOverride && ($this->cassignments[$experimentName] ?? null) !== $assignment->switchback->custom) {
			return false;
		}

		// A slot without an eligible cluster never consulted its rules or audience.
		if ($assignment->switchback->serving->status !== SwitchbackServing::ELIGIBLE) {
			return true;
		}

		// A read that captured its rule key before a callback could refresh validates against that snapshot.
		$ruleKey = $ruleKey ?? $this->ruleKey($data);
		if ($this->attrsSeq > $assignment->attrsSeq || $ruleKey !== $assignment->ruleKey) {
			$attrsSeq = $this->attrsSeq;
			if ($ruleKey !== $assignment->ruleKey || $data->assignmentRules !== null) {
				$rule = $this->resolveRule($data, false, $assignment->unitType);
				if (($rule['variant'] ?? null) !== $assignment->ruleVariant) {
					return false;
				}
			}

			if (!$assignment->ruleOverride && !empty($data->audience) && !empty((array) $data->audience)) {
				$result = $this->audienceMatcher->evaluate($data->audience, $this->getEvaluationAttributes());
				$newAudienceMismatch = $result !== null ? !$result : $assignment->audienceMismatch;
				if ($newAudienceMismatch !== $assignment->audienceMismatch) {
					return false;
				}
			}

			$assignment->ruleKey = $ruleKey;
			$assignment->attrsSeq = $attrsSeq;
		}
		return true;
	}

	/**
	 * The Collector's ContextAPI.switchbackServing at $now. The cluster is read whether or not the schedule can be drawn
	 * now, so rules, the audience and full-on still see the serving unit. A missing, empty or unreadable cluster map
	 * takes the legacy path: an ineligible control under a unit of the declared unitType, if set.
	 */
	private function resolveSwitchbackServing(Experiment $experiment, SwitchbackSources $sources, int $now): SwitchbackServing {
		if ($sources->paths === null) {
			return SwitchbackServing::legacy($experiment->unitType, $this->units);
		}
		return SwitchbackServing::resolve($sources->types, $sources->paths, $experiment->switchbackClusterValues ?? null, $this->units,
			function (SwitchbackAttributePath $path) use ($now) {
				$attribute = $this->latestAttribute($path->rootKey(), $now);
				return $attribute !== null ? $path->resolveAttribute($attribute->value) : null;
			});
	}

	/**
	 * The attribute the Collector records with an exposure at $now (ContextAPI.extractAttributes): among the attributes
	 * set at or before $now whose trimmed name matches, the latest setAt wins and a tie goes to the one set last.
	 * System attributes are never read.
	 */
	private function latestAttribute(string $name, int $now): ?object {
		$selected = null;
		foreach ($this->attributes as $attribute) {
			if ($attribute->setAt <= $now && trim($attribute->name, "\x00..\x20") === $name
				&& ($selected === null || $attribute->setAt >= $selected->setAt)) {
				$selected = $attribute;
			}
		}
		return $selected;
	}

	/**
	 * Records a switchback resolution under the current epoch. At most SWITCHBACK_RETAINED_PERIODS period indices are
	 * kept; the lowest index other than $period is evicted, so the slot just installed always survives. Exposure dedup
	 * therefore holds only within the retained window: re-entering an evicted period resolves it once more.
	 */
	private function retainSwitchbackPeriod(string $experimentName, int $generation, ?int $period): void {
		if (!isset($this->switchbackEpochs[$experimentName])) {
			$this->switchbackEpochs[$experimentName] = ['generation' => $generation, 'periods' => []];
		}
		if ($period === null) {
			return;
		}

		$periods = &$this->switchbackEpochs[$experimentName]['periods'];
		if (!in_array($period, $periods, true)) {
			$periods[] = $period;
			sort($periods);
		}
		while (count($periods) > self::SWITCHBACK_RETAINED_PERIODS) {
			$evict = $periods[0] === $period ? 1 : 0;
			unset($this->assignmentCache[$experimentName . self::SWITCHBACK_KEY_SEPARATOR . $periods[$evict]]);
			array_splice($periods, $evict, 1);
		}
	}

	/** Drops every slot of the experiment's switchback epoch, the bare-name slot included. */
	private function dropSwitchbackEpoch(string $experimentName): void {
		foreach ($this->switchbackEpochs[$experimentName]['periods'] as $period) {
			unset($this->assignmentCache[$experimentName . self::SWITCHBACK_KEY_SEPARATOR . $period]);
		}
		unset($this->assignmentCache[$experimentName], $this->switchbackEpochs[$experimentName]);
	}

	/** The assignmentCache key $assignment is cached under. */
	private static function assignmentCacheKey(Assignment $assignment): string {
		$period = ($assignment->switchback ?? null) !== null ? $assignment->switchback->period : null;
		return $period === null ? $assignment->name : $assignment->name . self::SWITCHBACK_KEY_SEPARATOR . $period;
	}

	/**
	 * Pins the arm of each of the experiment's holdouts on $assignment and flags it suppressed when any of them holds
	 * the unit out. A holdout whose unit is missing gets a null arm, which never suppresses and is re-resolved once
	 * the unit is set (invalidateAssignmentsMissingUnit).
	 *
	 * @param object[] $holdouts
	 */
	private function resolveHoldouts(Assignment $assignment, Experiment $experiment, array $holdouts): void {
		$holdoutAssignments = [];
		foreach ($holdouts as $holdout) {
			$holdoutAssignment = $this->getHoldoutAssignment($holdout, $experiment->unitType);
			$holdoutAssignments[] = $holdoutAssignment;

			if ($holdoutAssignment !== null
				&& self::isHeldOutBy($holdoutAssignment->variant, $holdoutAssignment->holdoutArmCount, $experiment->fullOnVariant)) {
				$assignment->suppressed = true;
			}
		}

		$assignment->holdouts = $holdouts;
		$assignment->holdoutAssignments = $holdoutAssignments;
	}

	/**
	 * Arm 0 always holds the unit out. In a 3-arm holdout, arm 1 holds out only experiments that are not full-on.
	 * The arm count comes from the split, never from holdoutType.
	 */
	private static function isHeldOutBy(int $holdoutVariant, int $holdoutArmCount, int $fullOnVariant): bool {
		return $holdoutVariant === 0
			|| ($holdoutArmCount === 3 && $holdoutVariant === 1 && $fullOnVariant === 0);
	}

	/**
	 * The unit's arm of $holdout, hashed with the covered experiment's unit type (not the holdout's own), or null when
	 * that unit is not set. Requires an installed definition from experimentHoldouts. One arm is kept per holdout and
	 * unit type until the holdout's iteration changes.
	 */
	private function getHoldoutAssignment(object $holdout, string $unitType): ?Assignment {
		$cacheKey = $holdout->id . ':' . $unitType;
		$cached = $this->holdoutAssignmentCache[$cacheKey] ?? null;
		if ($cached !== null && $cached->iteration === $holdout->iteration) {
			return $cached;
		}

		$uid = $this->units[$unitType] ?? null;
		if ($uid === null) {
			return null;
		}

		$assignment = new Assignment();
		$this->initializeAssignmentState($assignment);
		$assignment->id = $holdout->id;
		$assignment->name = $holdout->name;
		$assignment->iteration = $holdout->iteration;
		$assignment->unitType = $unitType;
		$assignment->variant = $this->getVariantAssigner($unitType, $uid)->assign($holdout->split, $holdout->seedHi, $holdout->seedLo);
		$assignment->assigned = true;
		$assignment->eligible = true;
		$assignment->holdoutArmCount = count($holdout->split);

		return $this->holdoutAssignmentCache[$cacheKey] = $assignment;
	}

	/**
	 * Whether $assignment was resolved against the experiment's current holdouts. Only each holdout's id and
	 * iteration count: a same-iteration seed or split edit must not force a duplicate exposure.
	 */
	private function holdoutSetMatches(string $experimentName, Assignment $assignment): bool {
		$pinned = $assignment->holdouts;
		$fresh = $this->experimentHoldouts[$experimentName] ?? null;
		if ($fresh === $pinned) {
			return true;
		}
		if ($fresh === null || $pinned === null || count($fresh) !== count($pinned)) {
			return false;
		}

		foreach ($fresh as $i => $holdout) {
			if ($holdout->id !== $pinned[$i]->id || $holdout->iteration !== $pinned[$i]->iteration) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Queues the experiment's own exposure, unless a holdout suppressed it or it is already exposed, and then each of
	 * its holdouts' exposures not yet queued, so an exposed assignment re-queues only arms the retained-event cap
	 * dropped. Callers skip exposed assignments while nothing is dropped, as in JS.
	 */
	private function triggerExposures(Assignment $assignment): void {
		if (($assignment->switchback ?? null) !== null) {
			// Stamped with the reading that resolved this call's period (java-sdk), since analysis derives the period from
			// exposedAt. It is kept on the slot rather than the context, so a nested SDK call cannot change it.
			// A callback in the read (a logger, a cluster attribute's serializer) may have closed the context.
			if (!$assignment->switchback->silent && !$this->closed) {
				$this->queueExposure($assignment, $assignment->switchback->readAt);
			}
			return;
		}

		if ($assignment->holdoutAssignments === null) {
			$this->queueExposure($assignment);
			return;
		}

		// A throwing event logger must not strand the remaining exposures: each is queued (and marked exposed) before
		// it is logged, so all of them are queued first and the first logger error is re-thrown afterwards.
		$error = null;
		if (!$assignment->suppressed || $assignment->overridden || $assignment->ruleOverride) {
			try {
				$this->queueExposure($assignment);
			}
			catch (Throwable $exception) {
				$error = $exception;
			}
		}
		else {
			$assignment->exposed = true;
			$assignment->served = true;
		}

		// Use the pinned arms, never a live re-resolution: an exposure callback may install a different decision epoch.
		foreach ($assignment->holdoutAssignments as $i => $holdoutAssignment) {
			if ($holdoutAssignment !== null) {
				$holdoutAssignment->name = $assignment->holdouts[$i]->name;
				try {
					$this->queueExposure($holdoutAssignment);
				}
				catch (Throwable $exception) {
					$error = $error ?? $exception;
				}
			}
		}

		if ($error !== null) {
			throw $error;
		}
	}

	public function getVariableValue(string $key, $defaultValue = null) {
		$this->checkReady();
		return $this->hasSwitchbacks ? $this->resolveSwitchbackVariableValue($key, $defaultValue, true)
			: $this->resolveVariableValue($key, $defaultValue, true);
	}

	public function peekVariableValue(string $key, $default) {
		$this->checkReady(false);
		return $this->hasSwitchbacks ? $this->resolveSwitchbackVariableValue($key, $default, false)
			: $this->resolveVariableValue($key, $default, false);
	}

	/**
	 * Resolves $key as the Java SDK's Context.getVariableAssignment does. The candidates are the experiments whose
	 * variants define $key, in ascending id order; the winner is the first one the unit is assigned, overridden or
	 * rule-assigned to. Only the winner is exposed (by getVariableValue, not peek), and when its variant lacks $key the
	 * default is returned: resolution never falls through to a later experiment because of the arm the unit got.
	 * With no winner, the first candidate a holdout held out supplies its control value (JS); a held-out candidate
	 * that does not win still queues its holdouts' exposures.
	 */
	private function resolveVariableValue(string $key, $default, bool $exposeAssignment) {
		$candidates = $this->indexVariables[$key] ?? [];
		if (!$this->hasHoldouts && $candidates !== []) {
			$assignment = $this->getAssignment($candidates[0]->data->name);
			if ($this->hasSwitchbacks || $this->hasHoldouts) {
				return $this->resolveSwitchbackVariableValue($key, $default, $exposeAssignment, $candidates);
			}
			if ($assignment->assigned || $assignment->overridden || $assignment->ruleOverride) {
				if ($exposeAssignment && !$assignment->exposed) {
					$this->triggerExposures($assignment);
				}
				return isset($assignment->variables) && property_exists($assignment->variables, $key)
					? $assignment->variables->{$key} : $default;
			}
			if (count($candidates) === 1) {
				if ($exposeAssignment) {
					$assignment->served = true;
				}
				return $default;
			}
			$firstAssignment = $assignment;
		}
		$walk = $candidates;
		$error = null;
		$selectedVariables = null;
		$liveCandidates = null;
		foreach ($walk as $index => $experimentVariables) {
			// A callback installed the first switchback: the rest of the walk continues with this walk's state.
			if ($this->hasSwitchbacks) {
				return $this->resolveSwitchbackVariableValue($key, $default, $exposeAssignment, array_slice($walk, $index),
					$error, $selectedVariables);
			}
			// Once a callback closes the context, a read already committed to throwing evaluates nothing more.
			if ($error !== null && $this->isClosed()) {
				throw $error;
			}
			$name = $experimentVariables->data->name;
			// With holdouts, a refresh by a callback earlier in the walk drops the candidates it removed or that no longer
			// define $key (an overridden one stays); without them the walk keeps main's snapshot of the candidates.
			if ($this->hasHoldouts) {
				// Unchanged unless a callback refreshed: the same array compares identical without a scan.
				if (($this->indexVariables[$key] ?? []) !== $candidates) {
					$candidates = $this->indexVariables[$key] ?? [];
					$liveCandidates = self::candidateNames($candidates);
				}
				if ($liveCandidates !== null && !isset($liveCandidates[$name]) && !array_key_exists($name, $this->overrides)) {
					continue;
				}
			}
			try {
				$assignment = $firstAssignment ?? $this->getAssignment($name);
				$firstAssignment = null;
			}
			catch (Throwable $exception) {
				throw $error ?? $exception;
			}
			// An audience getter may have refreshed while this candidate was decided: skip it, with no exposures, if the
			// installed data no longer has it define $key (unless overridden).
			if ($this->hasHoldouts && ($this->indexVariables[$key] ?? []) !== $candidates) {
				$candidates = $this->indexVariables[$key] ?? [];
				$liveCandidates = self::candidateNames($candidates);
				if (!isset($liveCandidates[$name]) && !array_key_exists($name, $this->overrides)) {
					continue;
				}
			}

			$wins = $assignment->assigned || $assignment->overridden || $assignment->ruleOverride;
			// A held-out candidate that does not win queues only its holdouts' exposures (never its own), so they count
			// the unit even when a later candidate wins. A logger error is deferred until the walk ends or reaches the
			// winner, so later held-out candidates are still queued.
			if ($exposeAssignment && ($wins || $assignment->suppressed)
				&& (!$assignment->exposed || ($this->hasHoldouts && $this->droppedHoldoutArms !== []))) {
				try {
					$this->triggerExposures($assignment);
				}
				catch (Throwable $exception) {
					$error = $error ?? $exception;
				}
			}

			if ($wins) {
				$selectedVariables = $assignment->variables ?? null;
				break;
			}
			// Passed over by an exposing read: as without holdouts, a later unit doesn't switch the key's winner.
			if ($exposeAssignment) {
				$assignment->served = true;
			}

			if ($assignment->suppressed && $assignment->variables !== null && $selectedVariables === null) {
				$selectedVariables = $assignment->variables;
			}
		}

		if ($error !== null) {
			throw $error;
		}

		if ($selectedVariables !== null && property_exists($selectedVariables, $key)) {
			return $selectedVariables->{$key};
		}

		return $default;
	}

	private function resolveSwitchbackVariableValue(string $key, $default, bool $exposeAssignment, ?array $remaining = null,
		?Throwable $error = null, ?object $selectedVariables = null) {
		$candidates = $remaining ?? $this->indexVariables[$key] ?? [];
		$liveCandidates = null;
		foreach ($candidates as $experimentVariables) {
			// Once a callback closes the context, a read already committed to throwing evaluates nothing more.
			if ($error !== null && $this->isClosed()) {
				throw $error;
			}
			$name = $experimentVariables->data->name;
			// With holdouts, a refresh by a callback earlier in the walk drops the candidates it removed or that no longer
			// define $key (an overridden one stays); without them the walk keeps main's snapshot of the candidates.
			if ($this->hasHoldouts || $this->hasSwitchbacks) {
				// Unchanged unless a callback refreshed: the same array compares identical without a scan.
				if (($this->indexVariables[$key] ?? []) !== $candidates) {
					$candidates = $this->indexVariables[$key] ?? [];
					$liveCandidates = self::candidateNames($candidates);
				}
				if ($liveCandidates !== null && !isset($liveCandidates[$name]) && !array_key_exists($name, $this->overrides)) {
					continue;
				}
			}
			try {
				$assignment = $this->getAssignment($name);
			}
			catch (Throwable $exception) {
				throw $error ?? $exception;
			}
			// An audience getter may have refreshed while this candidate was decided: skip it, with no exposures, if the
			// installed data no longer has it define $key (unless overridden).
			if (($this->hasHoldouts || $this->hasSwitchbacks) && ($this->indexVariables[$key] ?? []) !== $candidates) {
				$candidates = $this->indexVariables[$key] ?? [];
				$liveCandidates = self::candidateNames($candidates);
				if (!isset($liveCandidates[$name]) && !array_key_exists($name, $this->overrides)) {
					continue;
				}
			}

			$wins = $assignment->assigned || $assignment->overridden || $assignment->ruleOverride;
			// A held-out candidate that does not win queues only its holdouts' exposures (never its own), so they count
			// the unit even when a later candidate wins. A logger error is deferred until the walk ends or reaches the
			// winner, so later held-out candidates are still queued.
			if ($exposeAssignment && !($this->closed && $this->hasSwitchbacks) && ($wins || ($assignment->suppressed ?? false))
				&& (!$assignment->exposed || ($this->hasHoldouts && $this->droppedHoldoutArms !== []))) {
				try {
					$this->triggerExposures($assignment);
				}
				catch (Throwable $exception) {
					$error = $error ?? $exception;
				}
			}

			if ($wins) {
				$selectedVariables = $assignment->variables ?? null;
				break;
			}
			// Passed over by an exposing read: as without holdouts, a later unit doesn't switch the key's winner.
			if ($exposeAssignment) {
				$assignment->served = true;
			}

			if (($assignment->suppressed ?? false) && $assignment->variables !== null && $selectedVariables === null) {
				$selectedVariables = $assignment->variables;
			}
		}

		if ($error !== null) {
			throw $error;
		}

		if ($selectedVariables !== null && property_exists($selectedVariables, $key)) {
			return $selectedVariables->{$key};
		}

		return $default;
	}

	/**
	 * @param ExperimentVariables[] $candidates
	 * @return array<string, true>
	 */
	private static function candidateNames(array $candidates): array {
		$names = [];
		foreach ($candidates as $candidate) {
			$names[$candidate->data->name] = true;
		}
		return $names;
	}

	public function getVariableKeys(): array {
		$this->checkReady(false);
		$return = [];
		foreach ($this->indexVariables as $variable => $experiments) {
			// Keep the single-name shape for compatibility: the lowest-id experiment (first in the sorted list).
			$return[$variable] = $experiments[0]->data->name;
		}

		return $return;
	}

	public function setAttribute(string $name, string $value): Context {
		return $this->setAttributeValue($name, $value);
	}

	/** Sets an attribute without converting its value to a string. */
	public function setAttributeValue(string $name, $value): Context {
		// Every attribute is published, so a value the payload cannot hold (INF, NaN, a resource) would fail every
		// later publish. Strings are accepted unchecked, as in v1.0.3, including invalid UTF-8.
		if (!is_string($value)) {
			self::assertPublishable(sprintf('Attribute "%s" value', $name), $value);
		}

		$this->attributes[] = (object) [
			'name' => $name,
			'value' => $value,
			'setAt' => self::getTime(),
		];
		++$this->attrsSeq;

		return $this;
	}

	/**
	 * @param mixed $value
	 */
	private static function assertPublishable(string $what, $value): void {
		try {
			// A publish adds three levels (event, list, record) above the value, within json_encode's default 512.
			json_encode($value, JSON_THROW_ON_ERROR, 509);
		}
		catch (Throwable $exception) {
			throw new InvalidArgumentException(sprintf('%s cannot be published: %s', $what, $exception->getMessage()), 0, $exception);
		}
	}

	public function setAttributes(array $attributes): Context {
		foreach ($attributes as $key => $value) {
			$this->setAttribute($key, $value);
		}

		return $this;
	}

	/** Sets typed attributes, routing strings through the legacy extension hook. */
	public function setAttributeValues(array $attributes): Context {
		foreach ($attributes as $key => $value) {
			if (is_string($value)) {
				$this->setAttribute($key, $value);
			} else {
				$this->setAttributeValue($key, $value);
			}
		}
		return $this;
	}

	public function getAttribute(string $name) {
		foreach (array_reverse($this->attributes) as $attribute) {
			if ($attribute->name === $name) {
				return $attribute->value;
			}
		}

		return null;
	}

	public function getAttributes(): array {
		$result = [];
		foreach ($this->attributes as $attribute) {
			$result[$attribute->name] = $attribute->value;
		}

		return $result;
	}

	/**
	 * The client's non-empty `application` and `environment` names, for audience and rule conditions.
	 *
	 * @return array<string, string>
	 */
	private function getSystemAttributes(): array {
		$systemAttributes = [];

		$client = $this->sdk->getClient();

		$application = $client->getApplication();
		if ($application !== '') {
			$systemAttributes['application'] = $application;
		}

		$environment = $client->getEnvironment();
		if ($environment !== '') {
			$systemAttributes['environment'] = $environment;
		}

		return $systemAttributes;
	}

	/**
	 * System attributes overlaid by user attributes, for evaluation only; the publish payload uses user attributes.
	 *
	 * @return array<string, mixed>
	 */
	private function getEvaluationAttributes(): array {
		if ($this->evaluationAttributesSeq !== $this->attrsSeq) {
			$this->evaluationAttributes = array_replace($this->getSystemAttributes(), $this->getAttributes());
			$this->evaluationAttributesSeq = $this->attrsSeq;
		}

		return $this->evaluationAttributes;
	}

	private function getVariantAssigner(string $unitType, string $unitHash): VariantAssigner {
		return $this->assigners[$unitType] ?? ($this->assigners[$unitType] = new VariantAssigner($unitHash));
	}

	public function getTreatment(string $experimentName): int {
		$this->checkReady();
		$assignment = $this->getAssignment($experimentName);
		if (!$assignment->exposed || ($this->hasHoldouts && $this->droppedHoldoutArms !== [])) {
			$this->triggerExposures($assignment);
		}

		return $assignment->variant;
	}

	private function queueExposure(Assignment $assignment, ?int $exposedAt = null): void {
		// With holdouts, a logger can close the context between an experiment's exposure and its holdouts'; nothing
		// queued after that could be published. Without holdouts this keeps main's (and JS's) queueing.
		if (!empty($assignment->exposed) || ($this->closed && ($this->hasHoldouts || $this->hasSwitchbacks))) {
			return;
		}

		if ($this->droppedHoldoutArms !== []) {
			unset($this->droppedHoldoutArms[spl_object_id($assignment)]);
		}

		$exposure = new Exposure();
		$assignment->exposed = true;
		$assignment->served = true;
		$assignment->isUnitPinnedMissing = $assignment->isUnitPinnedMissing || $assignment->isRuleMissingUnit;
		$exposure->ingestAssignment($assignment);
		if ($exposedAt !== null) {
			$exposure->exposedAt = $exposedAt;
		}

		$this->exposures[] = $exposure;
		$this->exposureAssignments[] = $assignment;
		++$this->pendingCount;

		$this->logEvent(ContextEventLoggerEvent::Exposure, $exposure);
	}

	private function logEvent(string $event, ?object $data): void {
		if (!isset($this->eventLogger)) {
			return;
		}

		$this->eventLogger->handleEvent($this, new ContextEventLoggerEvent($event, $data));
	}

	/**
	 * Reports an error to the event logger as an Error event. Without an event logger nothing is written, as in
	 * v1.0.3.
	 */
	private function logError(Throwable $throwable): void {
		if (!isset($this->eventLogger)) {
			return;
		}

		$this->eventLogger->handleEvent($this, new ContextEventLoggerEvent(ContextEventLoggerEvent::Error, $throwable));
	}


	public function getContextData(): ContextData {
		return $this->data;
	}

	public function peekTreatment(string $experimentName): int {
		$this->checkReady();
		return $this->getAssignment($experimentName)->variant;
	}


	public function setUnits(array $units): Context {
		foreach ($units as $unitType => $uid) {
			if (is_int($uid) || is_float($uid)) {
				// Numbers are stored as their string form; other non-strings keep the v1.0.3 error.
				$uid = (string) $uid;
			}
			if (!is_string($uid)) {
				throw new InvalidArgumentException(
					sprintf('Unit set value with key "%s" must be of type string, %s passed', $unitType, gettype($uid)));
			}
			$this->setUnit((string) $unitType, $uid);
		}

		return $this;
	}

	public function getUnit(string $unitType): ?string {
		return $this->units[$unitType] ?? null;
	}

	public function getUnits(): array {
		return $this->units;
	}

	public function setOverrides(array $overrides): Context {
		// See note in ContextConfig::setUnits
		foreach ($overrides as $experimentName => $variant) {
			if (!is_int($variant)) {
				throw new InvalidArgumentException(
					sprintf('Override set value with key "%s" must be of type integer, %s passed', $experimentName, gettype($variant)));
			}
			$this->setOverride($experimentName, $variant);
		}

		return $this;
	}

	public function setOverride(string $experimentName, int $variant): Context {
		$this->overrides[$experimentName] = $variant;
		return $this;
	}

	public function setCustomAssignments(array $customAssignments): Context {
		// See note in ContextConfig::setUnits
		foreach ($customAssignments as $experimentName => $variant) {
			if (!is_int($variant)) {
				throw new InvalidArgumentException(
					sprintf('Custom assignment set value with key "%s" must be of type integer, %s passed', $experimentName, gettype($variant)));
			}

			$this->setCustomAssignment($experimentName, $variant);
		}

		return $this;
	}

	public function setCustomAssignment(string $experimentName, int $variant): Context {
		$this->cassignments[$experimentName] = $variant;
		return $this;
	}

	public function getOverride(string $experimentName): ?int {
		return $this->overrides[$experimentName] ?? null;
	}

	public function getCustomAssignment(string $experimentName) {
		return $this->cassignments[$experimentName] ?? null;
	}

	public function setUnit(string $unitType, string $uid): Context {
		$uid = self::validateUnit($unitType, $uid);

		if (array_key_exists($unitType, $this->units)) {
			if ($this->units[$unitType] !== $uid) {
				throw new InvalidArgumentException(sprintf('Unit "%s" UID is already set', $unitType));
			}
			return $this;
		}

		$this->units[$unitType] = $uid;
		$this->invalidateAssignmentsMissingUnit($unitType);
		return $this;
	}

	/**
	 * Evicts cached assignments resolved while $unitType was missing (a split rule, or a holdout arm), so they are
	 * re-resolved with the unit. Exposed ones are kept, since re-resolving would queue a second, conflicting exposure.
	 */
	private function invalidateAssignmentsMissingUnit(string $unitType): void {
		foreach ($this->assignmentCache ?? [] as $experimentName => $assignment) {
			if (($assignment->switchback ?? null) !== null) {
				// A switchback resolved before any linked unit was set is resolved again now that one may be. Only an
				// override published anything, so only an exposed override is kept.
				if ($assignment->switchback->serving->status === SwitchbackServing::ABSENT
					&& (!$assignment->overridden || !$assignment->exposed)) {
					unset($this->assignmentCache[$experimentName]);
				}
				continue;
			}

			if ($assignment->unitType !== $unitType) {
				continue;
			}

			// Holdout arms are drawn with the assignment's own unit type, so while it was missing every arm is null. A served
			// decision is kept even if the cap dropped its exposure, which only makes the exposure retryable.
			if (($assignment->isRuleMissingUnit && !$assignment->isUnitPinnedMissing)
				|| (!$assignment->served && $assignment->holdoutAssignments !== null)) {
				unset($this->assignmentCache[$experimentName]);
			}
		}
	}

	private static function validateUnit(string $unitType, string $uid): string {
		if (trim($uid) === '') {
			throw new InvalidArgumentException(sprintf('Unit "%s" UID must not be blank', $unitType));
		}

		return $uid;
	}

	public function getPendingCount(): int {
		return $this->pendingCount;
	}

	private function checkNotClosed(): void {
		if ($this->isClosed()) {
			throw new LogicException('ABSmartly Context is closed');
		}
	}

	public function flush(): void {
		if ($this->mainBatchPublishing && $this->eventHandler instanceof BatchPublisher) {
			$this->publishDeferred = true;
			return;
		}
		$this->recoveryAttempts = null;
		if (!$this->hasSwitchbacks) {
			$this->switchbackPublishFailed = false;
			$this->publishDeferred = false;
			$this->flushEvents(false);
			if (!$this->hasSwitchbacks && !$this->switchbackPublishFailed && ($this->publishDeferred || $this->closeDeferred)) {
				$this->flushEvents(false);
				if (!$this->hasSwitchbacks && $this->closeDeferred && !$this->pendingCount && !$this->switchbackPublishFailed) {
					try {
						$this->close();
					} catch (Throwable $exception) {
						return;
					}
					return;
				}
			}
			// The send's handler refreshed in the first switchback and asked to close: finish that close here, unless the
			// send failed, which leaves its batch and the close to the next publish(), as for switchback data.
			if (!$this->hasSwitchbacks || !$this->closeDeferred || $this->switchbackPublishFailed) {
				return;
			}
		}
		$this->flushSwitchbackEvents(false, false);
	}

	/**
	 * A callback may queue work or request close, but the active publisher owns the drain and its outcome. Work the
	 * callbacks queue during a send gets one more pass; anything queued after that stays for the next publish, and a
	 * close() that leaves work queued returns with the context open, as a failed one does.
	 */
	private function flushSwitchbackEvents(bool $rethrow, bool $closing): void {
		// A unit-data send is still in flight (its handler refreshed in the first switchback): leave its batch to that
		// send, which removes only what it submitted, so nothing it is sending is submitted again.
		if ($this->mainBatchPublishing && !$this->switchbackPublishing) {
			return;
		}
		if ($this->switchbackPublishing) {
			if ($this->inFlightExposures !== [] && !$this->mainBatchPublishing) {
				$this->flushEvents($rethrow, true);
			}
			return;
		}
		$this->switchbackPublishing = true;
		try {
			for ($pass = 0; $pass < self::SWITCHBACK_PUBLISH_PASSES && $this->pendingCount !== 0; ++$pass) {
				$this->switchbackPublishFailed = false;
				$this->flushEvents($rethrow);
				if ($this->switchbackPublishFailed) {
					return;
				}
			}
			if (($closing || $this->closeDeferred) && $this->pendingCount === 0 && !$this->closed && !$this->notifyingClose) {
				// Seal before notifying Close: callbacks cannot accept work that would have no publisher.
				$this->closed = true;
				try {
					$this->notifyCloseOnce();
				}
				catch (Throwable $exception) {
					$this->closed = false;
					throw $exception;
				}
				$this->closeDeferred = false;
			}
		}
		finally {
			$this->switchbackPublishing = false;
		}
	}

	/**
	 * Publishes the queued exposures and goals. On a collector failure the events stay queued so a later
	 * publish()/close() can retry them; when $rethrow is true (close()) the failure is also re-thrown to the
	 * caller, when false (publish()/flush()) it is only logged, as in v1.0.3.
	 */
	private function flushEvents(bool $rethrow, bool $nested = false): void {
		if ($this->getPendingCount() === 0) {
			return;
		}

		if ($this->isFailed()) {
			// A failed load remains marked failed even if refresh later applies data; drop events as in v1.0.3.
			$this->exposures = [];
			$this->exposureAssignments = [];
			$this->achievements = [];
			$this->pendingCount = 0;

			return;
		}

		if ($this->eventHandler instanceof BatchPublisher) {
			$this->mainBatchPublishing = true;
			try {
				[$groups, $pinned] = $this->publishGroups();
				$this->eventHandler->send($groups, $this->deferredEvents, $this->recoveryAttempts, function (PublishEvent $batch) {
					$this->removePublished($batch);
					$this->logPublished($batch);
				}, $this->retryFirst, fn() => $this->units, $pinned, $this->preparedGoals, $this->goalTurn);
			} catch (Exception $exception) {
				$this->publishFailed($exception, $rethrow);
			} finally {
				$this->mainBatchPublishing = false;
			}
			return;
		}

		if ($this->hasSwitchbacks && !$nested && !$this->publishEarlierSwitchbackUnits($rethrow)) {
			return;
		}
		if ($this->pendingCount === 0) {
			return;
		}

		$event = $this->buildPublishEvent();
		if ($nested) {
			$early = [];
			foreach ($this->exposureAssignments as $i => $assignment) {
				if ($this->publishedEarlier($i) && $assignment->switchback->units !== $this->units) {
					$early[spl_object_id($this->exposures[$i])] = true;
				}
			}
			$event->exposures = array_values(array_filter($event->exposures, static function ($exposure) use ($early) {
				return !isset($early[spl_object_id($exposure)]);
			}));
		}
		if ($this->inFlightExposures !== [] && $event->exposures === [] && $event->goals === []) {
			return;
		}

		$this->mainBatchPublishing = true;
		try {
			$snapshot = clone $event;
			$this->eventHandler->publish($event);
		}
		catch (Exception $exception) {
			$this->publishFailed($exception, $rethrow);
			return;
		}
		finally {
			$this->mainBatchPublishing = false;
		}

		$this->removePublished($snapshot);
		$this->logPublished($event);
	}

	private function publishGroups(): array {
		$main = $this->buildPublishEvent();
		$groups = [];
		$pinned = [];
		if ($this->goalTurn && $main->exposures) {
			foreach ($main->goals as $index => $goal) {
				if (!isset($this->deferredEvents[spl_object_id($goal)])) {
					$first = clone $main;
					$first->exposures = [];
					$first->goals = array_splice($main->goals, $index, 1);
					$groups[] = $first;
					break;
				}
			}
		}
		if ($this->hasSwitchbacks) {
			foreach ($this->exposureAssignments as $index => $assignment) {
				if (!$this->publishedEarlier($index)) {
					continue;
				}
				$pinned[spl_object_id($main->exposures[$index])] = true;
				$units = $assignment->switchback->units;
				if ($units === $this->units) {
					continue;
				}
				$key = serialize($units);
				if (!isset($groups[$key])) {
					$groups[$key] = new PublishEvent();
					$groups[$key]->setUnits($units);
					$groups[$key]->setAttributes($this->attributes);
				}
				$groups[$key]->exposures[] = $main->exposures[$index];
				unset($main->exposures[$index]);
			}
			$main->exposures = array_values($main->exposures);
		}
		if ($main->exposures || $main->goals) {
			$groups[] = $main;
		}
		return [$groups, $pinned];
	}

	private function removePublished(PublishEvent $event): void {
		if ($event->exposures !== $this->exposures || $event->goals !== $this->achievements) {
			$sent = [];
			foreach ($event->exposures as $exposure) {
				$sent[spl_object_id($exposure)] = true;
			}
			$this->removeExposures(static function ($exposure) use ($sent) {
				return isset($sent[spl_object_id($exposure)]);
			});
			$goals = [];
			foreach ($event->goals as $goal) {
				$goals[spl_object_id($goal)] = true;
			}
			$this->achievements = array_values(array_filter($this->achievements, static function ($goal) use ($goals) {
				return !isset($goals[spl_object_id($goal)]);
			}));
			$this->pendingCount = count($this->exposures) + count($this->achievements);
		}
		else {
			$this->exposures = [];
			$this->exposureAssignments = [];
			$this->achievements = [];
			$this->pendingCount = 0;
		}
	}

	/** Keeps the queued events for a retry, capped, and re-throws when $rethrow is true (close()). */
	private function publishFailed(Exception $exception, bool $rethrow): void {
		$this->switchbackPublishFailed = true;
		$this->logError($exception);
		$this->capRetainedEvents();

		if ($rethrow) {
			throw $exception;
		}
	}

	private function logPublished(PublishEvent $event): void {
		try {
			$this->logEvent(ContextEventLoggerEvent::Publish, $event);
		}
		catch (Throwable $exception) {
			// Not a publish failure, and re-entering the logger that just threw could loop: ignore it.
		}
	}

	/**
	 * Drops the oldest retained exposures and goals so the queue never exceeds $maxRetainedEvents, logging an Error
	 * event for each batch dropped. Exposures are dropped before goals.
	 */
	private function capRetainedEvents(): void {
		if ($this->maxRetainedEvents <= 0) {
			return;
		}

		// The early batch an outer publish is sending is not retained for retry, so it neither counts nor is dropped.
		$total = count($this->exposures) - count($this->inFlightExposures) + count($this->achievements);
		if ($total <= $this->maxRetainedEvents) {
			return;
		}

		$toDrop = $total - $this->maxRetainedEvents;

		$droppedAssignments = [];
		foreach ($this->exposures as $i => $exposure) {
			if (count($droppedAssignments) === $toDrop) {
				break;
			}
			if (!isset($this->inFlightExposures[spl_object_id($exposure)])) {
				$droppedAssignments[] = $this->exposureAssignments[$i];
				unset($this->exposures[$i], $this->exposureAssignments[$i]);
			}
		}
		$droppedExposures = count($droppedAssignments);
		if ($droppedExposures > 0) {
			$this->exposures = array_values($this->exposures);
			$this->exposureAssignments = array_values($this->exposureAssignments);
			$toDrop -= $droppedExposures;

			// Clearing an unsent exposure means a later read must be able to re-queue it, so reset the matching
			// cached assignment's `exposed` flag, unless the cache has since been replaced with a newer
			// assignment (which carries its own un-exposed state).
			foreach ($droppedAssignments as $assignment) {
				$cached = $this->assignmentCache[self::assignmentCacheKey($assignment)] ?? null;
				if ($cached === $assignment) {
					$assignment->exposed = false;
				}
				elseif (($this->holdoutAssignmentCache[$assignment->id . ':' . $assignment->unitType] ?? null) === $assignment) {
					$assignment->exposed = false;
					$this->droppedHoldoutArms[spl_object_id($assignment)] = $assignment;
				}
			}
		}

		$droppedGoals = 0;
		if ($toDrop > 0) {
			$droppedGoals = min($toDrop, count($this->achievements));
			$this->achievements = array_slice($this->achievements, $droppedGoals);
		}

		if ($this->deferredEvents || $this->preparedGoals) {
			$remaining = array_flip(array_map('spl_object_id', array_merge($this->exposures, $this->achievements)));
			$this->deferredEvents = array_intersect_key($this->deferredEvents, $remaining);
			$this->preparedGoals = array_intersect_key($this->preparedGoals, $remaining);
		}
		$dropped = $droppedExposures + $droppedGoals;
		$this->pendingCount -= $dropped;

		$errorMsg = sprintf(
			'ABsmartly SDK Error: Retained event queue exceeded %d; dropped the oldest %d events (%d exposures, %d goals)',
			$this->maxRetainedEvents,
			$dropped,
			$droppedExposures,
			$droppedGoals
		);
		$this->logError(new \RuntimeException($errorMsg));
	}

	private function buildPublishEvent(): PublishEvent {
		$event = new PublishEvent();
		$event->setUnits($this->units);
		$event->setAttributes($this->attributes);
		$event->exposures = $this->exposures;
		if ($this->inFlightExposures !== []) {
			$event->exposures = array_values(array_filter($this->exposures, function ($exposure) {
				return !isset($this->inFlightExposures[spl_object_id($exposure)]);
			}));
		}
		$event->goals = $this->achievements;

		return $event;
	}

	/** Removes the queued exposures, with their assignments, for which $sent returns true, keeping the rest a list. */
	private function removeExposures(callable $sent): void {
		foreach ($this->exposures as $i => $exposure) {
			if ($sent($exposure)) {
				unset($this->exposures[$i], $this->exposureAssignments[$i]);
			}
		}
		$this->exposures = array_values($this->exposures);
		$this->exposureAssignments = array_values($this->exposureAssignments);
	}

	/**
	 * Publishes, before the main batch, each queued switchback exposure whose serving was read before a unit was added,
	 * in its own batch with the units of that read: the Collector resolves the serving unit again from a publish's
	 * units, and a unit added since could make it drop the exposure or record it under another unit. Each batch is a
	 * separate handler call and Publish event. Batches are planned one at a time from the current queue and sent events
	 * are removed by identity, so a callback that queues events or publishes in between is safe. Returns false when a
	 * batch fails; it and the later events stay queued.
	 */
	private function publishEarlierSwitchbackUnits(bool $rethrow): bool {
		$pending = [];
		foreach ($this->exposures as $exposure) {
			$pending[spl_object_id($exposure)] = true;
		}
		while (($units = $this->earlierSwitchbackUnits($pending)) !== null) {
			$exposures = [];
			foreach ($this->exposureAssignments as $i => $assignment) {
				if (isset($pending[spl_object_id($this->exposures[$i])]) && $this->publishedEarlier($i)
					&& $assignment->switchback->units === $units) {
					$exposures[spl_object_id($this->exposures[$i])] = $this->exposures[$i];
				}
			}
			if ($exposures === []) {
				break;
			}

			$event = new PublishEvent();
			$event->setUnits($units);
			$event->setAttributes($this->attributes);
			$event->exposures = array_values($exposures);

			$outer = $this->inFlightExposures;
			$this->inFlightExposures += $exposures;
			try {
				$this->eventHandler->publish($event);
			}
			catch (Exception $exception) {
				$this->inFlightExposures = $outer;
				$this->publishFailed($exception, $rethrow);
				return false;
			}
			finally {
				$this->inFlightExposures = $outer;
			}

			$queued = count($this->exposures);
			$this->removeExposures(static function ($exposure) use ($exposures) {
				return isset($exposures[spl_object_id($exposure)]);
			});
			$this->pendingCount -= $queued - count($this->exposures);

			$this->logPublished($event);
		}

		return $this->earlierSwitchbackUnits() === null;
	}

	/** The served units of the first queued exposure that needs an earlier batch, or null when none does. */
	private function earlierSwitchbackUnits(?array $pending = null): ?array {
		foreach ($this->exposureAssignments as $i => $assignment) {
			if (($pending === null || isset($pending[spl_object_id($this->exposures[$i])]))
				&& $this->publishedEarlier($i) && $assignment->switchback->units !== $this->units) {
				return $assignment->switchback->units;
			}
		}
		return null;
	}

	/**
	 * Whether queued exposure $i goes in an early batch: an absent serving had no linked unit to protect (a unit added
	 * since is what lets the Collector record it), and one already being sent by an outer publish is not sent again.
	 */
	private function publishedEarlier(int $i): bool {
		$assignment = $this->exposureAssignments[$i];
		return ($assignment->switchback ?? null) !== null && $assignment->switchback->serving->status !== SwitchbackServing::ABSENT
			&& !isset($this->inFlightExposures[spl_object_id($this->exposures[$i])]);
	}

	/**
	 * @param object|array|null $properties any object, or an associative array
	 */
	public function track(string $goalName, ?object $properties = null): void {
		$this->checkNotClosed();
		$achievement = new GoalAchievement($goalName, static::getTime(), $properties);
		$this->achievements[] = $achievement;
		++$this->pendingCount;

		$this->logEvent(ContextEventLoggerEvent::Goal, $achievement);
	}

	/** @param object|array|null $properties an object or associative array */
	public function trackWithProperties(string $goalName, $properties = null): void {
		$this->checkNotClosed();
		$properties = $this->validateGoal($goalName, $properties);
		if ($properties !== null) {
			self::assertPublishable(sprintf("Goal '%s' properties", $goalName), $properties);
		}
		$this->track($goalName, $properties);
	}

	/**
	 * @param mixed $properties
	 */
	private function validateGoal(string $goalName, $properties): ?object {
		if ($properties === null) {
			return null;
		}

		if (Utils::isObject($properties)) {
			return clone $properties;
		}

		// Other objects (DTOs, ArrayObject, JsonSerializable) are kept as given so
		// they serialize exactly as in earlier releases.
		if (is_object($properties)) {
			return $properties;
		}

		if (is_array($properties) && $properties !== [] && array_keys($properties) !== range(0, count($properties) - 1)) {
			return (object) $properties;
		}

		throw new InvalidArgumentException(sprintf("Goal '%s' properties must be of type object.", $goalName));
	}

	public function publish(): void {
		$this->checkNotClosed();
		$this->flush();
	}

	public function refresh(): void {
		$this->checkNotClosed();
		if ($this->firstLoadInProgress) {
			return;
		}

		// setData() installs nothing until all of the data is processed, so a failure, including a TypeError from a
		// mistyped field or an Error logger that throws, keeps the previous data and its decisions in use.
		try {
			$data = $this->dataProvider->getContextData();
			$this->setData($data);
		}
		catch (Throwable $exception) {
			$this->logError($exception);
			return;
		}

		// The data is installed, so a throwing logger no longer rolls it back: assignments a Refresh handler built from
		// it must stay consistent with the data in use. Re-entering the logger that just threw could loop, so the error
		// is ignored, as for Publish (the JS SDK swallows logger errors the same way).
		try {
			$this->logEvent(ContextEventLoggerEvent::Refresh, $data);
		}
		catch (Throwable $exception) {
		}
	}

	/**
	 * Publishes any queued events and closes the context. A failed final publish is re-thrown and the context is
	 * left open (isClosed() stays false) with its events still queued, so calling close() again retries publishing
	 * them. The Close event is emitted only once the close succeeds. Called from the event handler while it sends an
	 * early switchback batch, close() records the request before any nested drain. Only the active publisher completes
	 * it, after draining accepted work; a failure leaves the request and unsent events retryable.
	 */
	public function close(): void {
		if ($this->isClosed()) {
			return;
		}
		if ($this->notifyingClose) {
			$this->nestedCloseRequested = true;
			return;
		}

		if ($this->mainBatchPublishing && $this->eventHandler instanceof BatchPublisher) {
			$this->closeDeferred = true;
			return;
		}
		$this->retryFirst = false;
		$this->recoveryAttempts = null;
		if ($this->hasSwitchbacks) {
			if ($this->switchbackPublishing || $this->mainBatchPublishing) {
				// From a callback: the running publish completes the close once its work is drained.
				$this->closeDeferred = true;
			}
			$wasFinalizing = $this->finalizing;
			$this->finalizing = true;
			try {
				$this->flushSwitchbackEvents(true, true);
			}
			finally {
				$this->finalizing = $wasFinalizing;
			}
			return;
		}

		$this->finalizing = true;
		try {
			if ($this->getPendingCount() > 0) {
				$this->flushEvents(true);
			}
			if ($this->pendingCount && !$this->hasSwitchbacks && $this->eventHandler instanceof BatchPublisher) {
				$this->flushEvents(true);
				if ($this->pendingCount) {
					return;
				}
			}
			// The send's handler refreshed in the first switchback: finish through the switchback publisher.
			if ($this->hasSwitchbacks) {
				$this->flushSwitchbackEvents(true, true);
				return;
			}
		}
		finally {
			$this->finalizing = false;
		}

		$this->notifyingClose = true;
		try {
			$goalsBeforeClose = $this->achievements;
			$exposuresBeforeClose = $this->exposures;
			$this->notifyCloseOnce();
			$queuedDuringClose = $this->achievements !== $goalsBeforeClose || $this->exposures !== $exposuresBeforeClose;
			if ($this->pendingCount && ($this->nestedCloseRequested || $queuedDuringClose)) {
				$this->closeDeferred = true;
				if (!isset($this->eventHandler)) {
					return;
				}
				$this->flushEvents(true);
				if ($this->pendingCount) {
					return;
				}
			}
			$this->closeDeferred = false;
			$this->closed = true;
		} finally {
			$this->notifyingClose = false;
			$this->nestedCloseRequested = false;
		}
	}

	private function notifyCloseOnce(): void {
		if (!$this->closeNotified) {
			$this->logEvent(ContextEventLoggerEvent::Close, null);
			$this->closeNotified = true;
		}
	}

}
