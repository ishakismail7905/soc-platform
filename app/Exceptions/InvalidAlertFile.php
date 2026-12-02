<?php

namespace App\Exceptions;

use RuntimeException;

/** An uploaded alert file that cannot be read as a whole. The message is shown to the uploader. */
class InvalidAlertFile extends RuntimeException {}
