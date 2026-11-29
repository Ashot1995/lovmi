<?php

namespace App\Exceptions;

use RuntimeException;

/** A moderation request that would leave a member or profile in an invalid state. */
class ModerationNotAllowed extends RuntimeException {}
