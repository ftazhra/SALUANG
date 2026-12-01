<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
class QuizQuestion extends Model
{
    use SoftDeletes;

    protected $table = 'quiz_questions';
    protected $fillable = [
        'subchapter_id',
        'created_by',
        'nomor_soal',
        'activity_type',
        'activity_payload',
        'pertanyaan',
        'pilihan_a',
        'pilihan_b',
        'pilihan_c',
        'pilihan_d',
        'kunci_jawaban',
        'pembahasan',
        'is_published',
    ];
    protected $casts = [
        'nomor_soal' => 'integer',
        'activity_payload' => 'array',
        'is_published' => 'boolean',
    ];
    /*
    |--------------------------------------------------------------------------
    | RELASI KE SUBBAB
    |--------------------------------------------------------------------------
    | Setiap soal kuis hanya dimiliki oleh satu Subbab.
    */
    public function subchapter(): BelongsTo
    {
        return $this->belongsTo(Subchapter::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}