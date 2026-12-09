<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Uma abertura do link do orçamento (trilha: hora do servidor, IP e aparelho). Nunca muda nem se apaga. */
class PublicLinkView extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['public_link_id', 'ip', 'user_agent'];
}
