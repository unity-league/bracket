<?php

namespace Unity\Bracket\Exceptions;

use InvalidArgumentException;

/**
 * Something that makes no sense, never something the engine only disagrees
 * with: who may do what is up to the application.
 */
class BracketException extends InvalidArgumentException {}
