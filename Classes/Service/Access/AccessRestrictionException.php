<?php

/**
 * This file is part of the package meine-krankenkasse/typo3-search-algolia.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MeineKrankenkasse\Typo3SearchAlgolia\Service\Access;

use RuntimeException;
use Throwable;

/**
 * Thrown when it cannot be decided which records must stay out of the index, because the
 * records cannot be read or a listener fails.
 *
 * @author  Rico Sonntag <rico.sonntag@netresearch.de>
 * @license Netresearch https://www.netresearch.de
 * @link    https://www.netresearch.de
 */
final class AccessRestrictionException extends RuntimeException
{
    /**
     * Constructor.
     *
     * @param string         $message          The message
     * @param int            $code             The code
     * @param Throwable|null $previous         The error behind the failure
     * @param int[]          $closedRecordUids The records that must not be in the index whatever the open part of the decision is
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly array $closedRecordUids = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Returns the records that must not be in the index whatever the open part of the
     * decision is, so that a caller can remove their documents all the same. Besides the
     * closed records these are the content elements that no visitor can see.
     *
     * @return int[] The records, an empty list does not mean that all records are open
     */
    public function getClosedRecordUids(): array
    {
        return $this->closedRecordUids;
    }
}
