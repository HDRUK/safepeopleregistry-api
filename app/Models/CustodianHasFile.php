<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Custodian that uploaded a file. Used for User declaration PDFs.
 *
 * @property int $custodian_id
 * @property int $file_id
 */
class CustodianHasFile extends Model
{
    protected $table = 'custodian_has_files';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'file_id';

    protected $fillable = [
        'custodian_id',
        'file_id',
    ];
}
