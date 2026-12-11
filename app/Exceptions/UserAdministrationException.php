<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A refused account operation. The message is safe to show in the UI.
 */
final class UserAdministrationException extends RuntimeException {}
