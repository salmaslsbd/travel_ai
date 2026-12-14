<?php

namespace App\Services\Rag;

// Dilempar bila retrieval tidak menemukan satu pun tempat yang memenuhi kriteria.
class NoCandidatesException extends \RuntimeException
{
}
