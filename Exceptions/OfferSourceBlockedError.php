<?php
namespace kabachello\Shopper\Exceptions;

/**
 * Thrown if a shop refuses requests of an offer source (e.g. HTTP 403 or 429) - further requests make no sense now
 * 
 * @author Andrej Kabachnik
 */
class OfferSourceBlockedError extends OfferSourceError
{
}
