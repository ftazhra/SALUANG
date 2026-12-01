<?php

namespace App\Services;

use App\Models\Chapter;
use App\Models\Subchapter;
use App\Models\SubchapterMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TeacherMaterialFeedService
{
    public function forTeacher(
        Request $request,
        SchoolAccessService $schoolAccess
    ): array {
        $teacher = $request->user();
        abort_unless(
            $teacher && $schoolAccess->isAuthorizedIpaTeacher($teacher),
            403,
            'Fitur ini hanya tersedia bagi Guru IPA yang telah disetujui.'
        );

        $ownedChapters = Chapter::query()
            ->where('user_id', $teacher->id)
            ->with([
                'guru:id,name',
                'subchapters.creator:id,name',
                'subchapters.media',
                'subchapters.contentBlocks.media',
            ])
            ->orderBy('nomor_bab')
            ->get();

        $teacherIds = $schoolAccess->ipaTeacherIdsInSameSchool($teacher);
        $sharedChapters = Chapter::query()
            ->whereIn('user_id', $teacherIds)
            ->where('user_id', '!=', $teacher->id)
            ->with([
                'guru:id,name',
                'subchapters.creator:id,name',
                'subchapters.media',
                'subchapters.contentBlocks.media',
            ])
            ->orderBy('nomor_bab')
            ->get();

        $chapters = $ownedChapters
            ->concat($sharedChapters)
            ->sortBy(fn (Chapter $chapter) => [
                (int) $chapter->nomor_bab,
                mb_strtolower($chapter->judul),
                (int) $chapter->id,
            ])
            ->values();

        $chapters->each(function (Chapter $chapter) use ($teacher) {
            $chapterOwner = (int) $chapter->user_id === (int) $teacher->id;
            $chapter->setAttribute('can_manage', true);
            $chapter->setAttribute('can_contribute', true);
            $chapter->setAttribute('is_owner', $chapterOwner);
            $chapter->setAttribute('owner_name', $chapter->guru?->name);

            $chapter->subchapters->each(function (Subchapter $subchapter) use (
                $teacher,
                $chapter
            ) {
                $creatorId = (int) ($subchapter->created_by ?? $chapter->user_id);
                $subchapter->setAttribute('can_manage', true);
                $subchapter->setAttribute(
                    'is_owner',
                    $creatorId === (int) $teacher->id
                );
                $subchapter->setAttribute(
                    'owner_name',
                    $subchapter->creator?->name ?? $chapter->guru?->name
                );
            });

            $this->attachMaterialBlocks($chapter);
        });

        return [
            'chapters' => $chapters,
            'image_library' => $this->imageLibrary(),
            'video_library' => $this->videoLibrary($request, $schoolAccess),
        ];
    }

    private function attachMaterialBlocks(Chapter|Subchapter $subject): void
    {
        if ($subject instanceof Chapter) {
            $subject->subchapters->each(function (Subchapter $subchapter) {
                $blocks = $subchapter->materialBlocks();
                $subchapter->makeHidden('contentBlocks');
                $subchapter->setAttribute('content_blocks', $blocks);
            });

            return;
        }

        $blocks = $subject->materialBlocks();
        $subject->makeHidden('contentBlocks');
        $subject->setAttribute('content_blocks', $blocks);
    }

    private function imageLibrary(): array
    {
        $files = glob(public_path('images/*'));
        if ($files === false) {
            throw new RuntimeException('Pustaka gambar SALUANG tidak dapat dibaca.');
        }

        $images = [];
        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (
                !is_file($file)
                || !in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)
            ) {
                continue;
            }

            $path = 'images/' . basename($file);
            $images[] = [
                'path' => $path,
                'url' => asset($path),
                'name' => pathinfo($file, PATHINFO_FILENAME),
            ];
        }

        return $images;
    }

    private function videoLibrary(
        Request $request,
        SchoolAccessService $schoolAccess
    ): array {
        return $this->availableVideoLibraryQuery($request, $schoolAccess)
            ->latest('id')
            ->limit(100)
            ->get(['id', 'title', 'storage_path'])
            ->filter(
                fn (SubchapterMedia $media) =>
                    Storage::disk('material_public')->exists($media->storage_path)
            )
            ->map(fn (SubchapterMedia $media) => [
                'id' => $media->id,
                'title' => $media->title ?: 'Video tersimpan ' . $media->id,
            ])
            ->values()
            ->all();
    }

    private function availableVideoLibraryQuery(
        Request $request,
        SchoolAccessService $schoolAccess
    ): Builder {
        $teacher = $request->user();
        $teacherIds = $schoolAccess->ipaTeacherIdsInSameSchool($teacher);

        return SubchapterMedia::query()
            ->where('media_type', 'video')
            ->whereIn('source', ['upload', 'library'])
            ->whereNotNull('storage_path')
            ->whereHas('subchapter', function ($subchapters) use ($teacher, $teacherIds) {
                $subchapters->where(function ($accessible) use ($teacher, $teacherIds) {
                    $accessible->whereHas(
                        'chapter',
                        fn ($chapters) => $chapters->where('user_id', $teacher->id)
                    )->orWhere(function ($shared) use ($teacherIds) {
                        $shared->whereHas('chapter', function ($chapters) use ($teacherIds) {
                            $chapters->whereIn('user_id', $teacherIds);
                        });
                    });
                });
            });
    }
}
