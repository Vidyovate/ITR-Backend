<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Security hardening:
 *  - email_otps     one-time codes for email verification and password reset (stored hashed)
 *  - login_events   audit of every login attempt (IP, device, success / reason)
 *  - personal details, income, deductions and document data are encrypted at rest (APP_KEY)
 *  - uploaded files are encrypted on disk
 *  - users who registered before email verification existed are marked verified
 */
return new class extends Migration
{
    private const FILING_COLS = ['personal', 'income', 'deductions'];

    private const DOC_JSON_COLS = ['extracted_data', 'confirmed_data'];

    public const FILE_MARKER = "TSENC1\n";

    public function up(): void
    {
        Schema::create('email_otps', function (Blueprint $t) {
            $t->id();
            $t->string('email', 190);
            $t->string('purpose', 20);                       // verify | reset
            $t->string('code_hash');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('last_sent_at');
            $t->timestamps();
            $t->unique(['email', 'purpose']);
        });

        Schema::create('login_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('login', 190)->nullable();            // what was typed (email / mobile / PAN)
            $t->string('event', 30);                          // login | failed | locked | unverified | otp_verified | password_reset | password_changed | logout_all
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
        });

        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => now()]);

        // JSON columns → text, then encrypt what is already stored
        Schema::table('filings', function (Blueprint $t) {
            foreach (self::FILING_COLS as $c) {
                $t->longText($c)->nullable()->change();
            }
        });
        Schema::table('documents', function (Blueprint $t) {
            foreach (self::DOC_JSON_COLS as $c) {
                $t->longText($c)->nullable()->change();
            }
        });
        $this->convert('filings', self::FILING_COLS, true);
        $this->convert('documents', [...self::DOC_JSON_COLS, 'raw_text'], true);
        $this->convertFiles(true);
    }

    public function down(): void
    {
        $this->convertFiles(false);
        $this->convert('documents', [...self::DOC_JSON_COLS, 'raw_text'], false);
        $this->convert('filings', self::FILING_COLS, false);
        Schema::table('documents', function (Blueprint $t) {
            foreach (self::DOC_JSON_COLS as $c) {
                $t->json($c)->nullable()->change();
            }
        });
        Schema::table('filings', function (Blueprint $t) {
            foreach (self::FILING_COLS as $c) {
                $t->json($c)->nullable()->change();
            }
        });
        Schema::dropIfExists('login_events');
        Schema::dropIfExists('email_otps');
    }

    private function convert(string $table, array $cols, bool $encrypt): void
    {
        DB::table($table)->select(['id', ...$cols])->orderBy('id')->chunkById(200, function ($rows) use ($table, $cols, $encrypt) {
            foreach ($rows as $row) {
                $set = [];
                foreach ($cols as $c) {
                    $v = $row->{$c};
                    if ($v === null || $v === '') {
                        continue;
                    }
                    $isEnc = $this->isEncrypted($v);
                    if ($encrypt && !$isEnc) {
                        $set[$c] = Crypt::encryptString($v);
                    } elseif (!$encrypt && $isEnc) {
                        $set[$c] = Crypt::decryptString($v);
                    }
                }
                if ($set) {
                    DB::table($table)->where('id', $row->id)->update($set);
                }
            }
        });
    }

    private function convertFiles(bool $encrypt): void
    {
        $disk = Storage::disk(config('taxsaathi.extraction.disk', 'local'));
        DB::table('documents')->whereNotNull('path')->orderBy('id')->chunkById(200, function ($rows) use ($disk, $encrypt) {
            foreach ($rows as $row) {
                if (!$disk->exists($row->path)) {
                    continue;
                }
                $raw = $disk->get($row->path);
                $isEnc = str_starts_with($raw, self::FILE_MARKER);
                if ($encrypt && !$isEnc) {
                    $disk->put($row->path, self::FILE_MARKER . Crypt::encryptString($raw));
                } elseif (!$encrypt && $isEnc) {
                    $disk->put($row->path, Crypt::decryptString(substr($raw, strlen(self::FILE_MARKER))));
                }
            }
        });
    }

    private function isEncrypted(string $v): bool
    {
        try {
            Crypt::decryptString($v);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
};
