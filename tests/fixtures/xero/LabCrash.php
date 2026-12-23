<?php
/**
 * Stands in for a PHP process that died at a named point (SPEC §12).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

/**
 * Thrown by the Xero lab at a crash point; the test catches it and carries on as if the process were gone.
 */
final class LabCrash extends \RuntimeException {
}
