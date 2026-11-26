<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

/**
 * A rule-based candidate search couldn't run: OpenSearch failed and core
 * didn't fall back to the database (SHOPWARE_ES_THROW_EXCEPTION or the test
 * environment), or failed earlier in the same request (FEAT-0009 R6).
 * RuleBasedType turns it into an empty placement; core has already logged
 * the error.
 *
 * @internal
 */
class CandidateSearchUnavailable extends \RuntimeException
{
    public static function openSearchFailed(?\Throwable $previous = null): self
    {
        return new self('The rule-based candidate search through OpenSearch failed in this request.', 0, $previous);
    }
}
