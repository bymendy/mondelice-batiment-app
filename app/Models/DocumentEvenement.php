<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Ce qui arrive à un envoi de document (lot 3.7-B1). Une ligne ne change plus.
 *
 * @property int $id
 * @property int $envoi_id
 * @property string $type lien_cree, email_envoye, email_echec, page_ouverte, telecharge ou lien_annule.
 * @property \Illuminate\Support\Carbon $survenu_le
 * @property bool $suspect_robot
 * @property string|null $ip_reduite
 * @property string|null $agent_resume
 */
class DocumentEvenement extends Model
{
    use BelongsToTenant;

    public const TYPES = ['lien_cree', 'email_envoye', 'email_echec', 'page_ouverte', 'telecharge', 'lien_annule'];

    public $timestamps = false;

    protected $table = 'document_evenements';

    protected $fillable = [];

    protected $casts = [
        'survenu_le' => 'datetime',
        'suspect_robot' => 'boolean',
    ];
}
