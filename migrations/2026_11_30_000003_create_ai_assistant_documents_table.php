<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('ai_assistant_documents')) Schema::create('ai_assistant_documents', static function (Blueprint $t) {
            $t->string('id',48)->primary(); $t->unsignedInteger('user_id')->index();
            $t->string('name',200); $t->string('source',20); $t->unsignedInteger('bytes');
            $t->unsignedInteger('characters'); $t->longText('text'); $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('ai_assistant_documents'); }
};
