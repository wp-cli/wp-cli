<?php

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;

return RectorConfig::configure()
	->withPaths(
		[
			__DIR__ . '/php',
			__DIR__ . '/tests',
		]
	)
	->withSkip(
		[
			__DIR__ . '/tests/data',
		]
	)
	->withRules(
		[
			RemoveUselessParamTagRector::class,
			RemoveUselessReturnTagRector::class,
		]
	);
