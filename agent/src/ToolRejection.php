<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use RuntimeException;

/** An intentionally public business message. Never pass an exception message or sensitive data here. */
final class ToolRejection extends RuntimeException {}
