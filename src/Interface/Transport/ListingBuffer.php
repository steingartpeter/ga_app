<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** A soronként egy nevet tartalmazó lista fogadása, korlátozott méretben. */
final class ListingBuffer
{
    private string $text = '';
    private bool $isComplete = true;

    /** @return int az elfogadott bájtok száma; a kapottnál kevesebb leállítja az átvitelt */
    public function append(string $chunk): int
    {
        if (strlen($this->text) + strlen($chunk) > RemoteListing::MAX_BYTES) {
            $this->text .= substr($chunk, 0, RemoteListing::MAX_BYTES - strlen($this->text));
            $this->isComplete = false;

            return 0;
        }
        $this->text .= $chunk;

        return strlen($chunk);
    }

    public function isComplete(): bool
    {
        return $this->isComplete;
    }

    public function listing(): RemoteListing
    {
        // Csonkolt listában az utolsó név is félbevágott lehet.
        $end = $this->isComplete ? strlen($this->text) : (int) strrpos("\n{$this->text}", "\n");
        $text = substr($this->text, 0, $end);

        return new RemoteListing(
            array_values(array_filter(
                preg_split('/\r?\n/', $text) ?: [],
                static fn (string $name): bool => $name !== '',
            )),
            $this->isComplete,
        );
    }
}
