<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files belonging to a message — what someone sent us, and what an agent
 * sends back.
 *
 * The bytes live in object storage from the first commit rather than on local
 * disk. Moving them later would mean relocating every file *and* rewriting
 * every reference, which is why it was one of the decisions taken up front.
 *
 * This table holds only where a file is and what it claims to be. The disk is
 * stored per row so files can be migrated between buckets or providers a batch
 * at a time, instead of the whole system depending on one config value being
 * whatever it was when the oldest file was written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();

            // Which disk holds it, so migrating storage doesn't require every
            // existing row to move at the same instant.
            $table->string('disk', 32);

            // Our generated key, never anything the sender chose. A filename
            // from an email is attacker-controlled: it can contain slashes,
            // traversal, or a name that collides with someone else's file.
            $table->string('path', 512);

            // What it was called when it arrived, used only as the name we
            // offer on download.
            $table->string('filename', 255);

            // As declared by the sender. Not trusted for serving — downloads
            // are forced to attachment disposition regardless — but useful for
            // showing an icon and for deciding what to preview later.
            $table->string('mime_type', 191)->nullable();

            $table->unsignedBigInteger('size_bytes');

            // SHA-256 of the contents. Cheap to compute on the way in, and the
            // only way to answer "is this the file we stored" after the fact.
            $table->string('checksum', 64)->nullable();

            // Inline parts are the images inside an HTML body — signature
            // logos, mostly. Listing those beside real attachments would bury
            // the document someone actually sent under three copies of a
            // company logo, so they are marked and can be hidden.
            $table->string('disposition', 16)->default('attachment');
            $table->string('content_id', 255)->nullable();

            $table->timestamps();

            $table->index(['tenant_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
