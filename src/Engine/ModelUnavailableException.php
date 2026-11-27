<?php

namespace AskRex\Engine;

/**
 * A Gemini model can't answer right now (overloaded, unavailable or out of daily quota),
 * so GeminiClient tries its next fallback model.
 */
class ModelUnavailableException extends \RuntimeException
{
}
