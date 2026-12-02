<?php

namespace App\Enums;

/** What a case note records: a note, an action taken, or the IT Manager's comment when returning a case. */
enum CaseNoteKind: string
{
    case Note = 'note';
    case Action = 'action';
    case ReturnComment = 'return_comment';

    public function label(): string
    {
        return match ($this) {
            self::Note => 'Note',
            self::Action => 'Action',
            self::ReturnComment => 'Returned by IT Manager',
        };
    }
}
