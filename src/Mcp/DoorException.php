<?php

namespace AskRex\Mcp;

/**
 * A door call that failed (network, HTTP or JSON-RPC error). The code is the JSON-RPC error code when there is one, e.g.
 * -32001 not authorised, -32004 door switched off.
 */
class DoorException extends \RuntimeException
{
}
