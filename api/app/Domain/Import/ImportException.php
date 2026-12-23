<?php

declare(strict_types=1);

namespace App\Domain\Import;

use RuntimeException;

/** A file of the import could not be read or does not have the shape an importer needs. */
final class ImportException extends RuntimeException {}
