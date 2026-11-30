<?php
/**
 * A builder document whose stored data is not valid.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a document's stored data cannot be decoded at all (cut short by a failed save or a bad import).
 * The builder cannot render such data either, so what the document held counts as absent, unlike data that
 * is there and only too large to read. It is an \UnexpectedValueException, so a reader that treats every
 * unreadable document alike needs no change.
 */
final class InvalidDocumentData extends \UnexpectedValueException {
}
