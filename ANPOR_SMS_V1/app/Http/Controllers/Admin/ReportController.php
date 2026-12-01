<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\Playlist;
use App\Models\Screen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Unified Single Report Module (Image 1, 2, 3, 4 Replica)
     */
    public function index(Request $request)
    {
        $allMedia = Media::query()->orderBy('name')->get();
        $allPlaylists = Playlist::query()->orderBy('name')->get();
        $allScreens = Screen::query()->orderBy('screen_name')->get();

        $todayDisplay = date('m/d/Y');
        $todayYmd = date('Y-m-d');
        $fromDateRaw = $request->input('from_date', $todayDisplay);
        $endDateRaw = $request->input('end_date', $todayDisplay);
        $fromDate = $this->normalizeDate($fromDateRaw, $todayYmd);
        $endDate = $this->normalizeDate($endDateRaw, $todayYmd);

        $isGenerating = $request->has('generate') || $request->has('report_type');
        $reportType = $request->input('report_type');
        if ($reportType && !in_array(strtolower($reportType), ['media', 'playlist', 'display'])) {
            $reportType = 'media';
        }
        if ($reportType) {
            $reportType = strtolower($reportType);
        }

        $itemId = $request->input('item_id');

        $reportData = null;
        if ($isGenerating && $reportType) {
            if (empty($itemId)) {
                $itemId = 'all';
            }
            $reportData = $this->calculateReportData($fromDate, $endDate, $reportType, $itemId, $allMedia, $allPlaylists, $allScreens);
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $reportData,
            ]);
        }

        return view('admin.reports.index', [
            'allMedia' => $allMedia,
            'allPlaylists' => $allPlaylists,
            'allScreens' => $allScreens,
            'fromDate' => $fromDate,
            'endDate' => $endDate,
            'fromDateDisplay' => $this->formatDateDisplay($fromDate),
            'endDateDisplay' => $this->formatDateDisplay($endDate),
            'reportType' => $reportType,
            'itemId' => $itemId,
            'reportData' => $reportData,
            'showReport' => ($isGenerating && $reportData !== null),
        ]);
    }

    /**
     * Normalize date string (handles MM/DD/YYYY and YYYY-MM-DD).
     */
    protected function normalizeDate(?string $date, ?string $default = null): string
    {
        if ($default === null) {
            $default = date('Y-m-d');
        }
        if (empty($date)) {
            return $default;
        }
        $date = trim($date);
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $date, $matches)) {
            return sprintf('%04d-%02d-%02d', $matches[3], $matches[1], $matches[2]);
        }
        $ts = strtotime($date);
        return $ts ? date('Y-m-d', $ts) : $default;
    }

    /**
     * Format date for MM/DD/YYYY display as in screenshots
     */
    protected function formatDateDisplay(string $ymd): string
    {
        $ts = strtotime($ymd);
        return $ts ? date('m/d/Y', $ts) : date('m/d/Y');
    }

    /**
     * Calculate hits, duration, displays, and table rows using existing project data.
     */
    public function calculateReportData(string $fromDate, string $endDate, string $reportType, mixed $itemId, $allMedia, $allPlaylists, $allScreens): array
    {
        // Ensure chronological date range
        if ($fromDate > $endDate) {
            $tmp = $fromDate;
            $fromDate = $endDate;
            $endDate = $tmp;
        }

        $query = DB::table('screen_heartbeats')
            ->whereDate('reported_at', '>=', $fromDate)
            ->whereDate('reported_at', '<=', $endDate)
            ->where('status', 'playing')
            ->whereNotNull('media_id');

        $selectedItemName = 'All';

        if ($reportType === 'media') {
            if ($itemId && $itemId !== 'all') {
                $query->where('media_id', $itemId);
                $m = $allMedia->firstWhere('id', (int)$itemId);
                if ($m) {
                    $selectedItemName = $m->name . ($m->type ? ' (' . $m->type . ')' : '');
                }
            } else {
                $selectedItemName = 'All Media';
            }
        } elseif ($reportType === 'playlist') {
            if ($itemId && $itemId !== 'all') {
                $query->where('playlist_id', $itemId);
                $p = $allPlaylists->firstWhere('id', (int)$itemId);
                if ($p) {
                    $selectedItemName = $p->name;
                }
            } else {
                $query->whereNotNull('playlist_id');
                $selectedItemName = 'All Playlists';
            }
        } elseif ($reportType === 'display') {
            if ($itemId && $itemId !== 'all') {
                $query->where('screen_id', $itemId);
                $s = $allScreens->firstWhere('id', (int)$itemId);
                if ($s) {
                    $selectedItemName = $s->screen_name . ' (' . $s->screen_code . ')';
                }
            } else {
                $query->whereNotNull('screen_id');
                $selectedItemName = 'All Displays';
            }
        }

        $rawRows = $query->selectRaw('DATE(reported_at) as day, screen_id, playlist_id, media_id, count(*) as count')
            ->groupBy('day', 'screen_id', 'playlist_id', 'media_id')
            ->orderBy('day', 'desc')
            ->get();

        $screensMap = $allScreens->keyBy('id');
        $mediaMap = $allMedia->keyBy('id');
        $defaultImgDuration = (int) config('signage.default_image_duration', 10);

        $playlistItems = \App\Models\PlaylistItem::query()
            ->with('media')
            ->get()
            ->groupBy(fn ($item) => $item->playlist_id . '_' . $item->media_id);

        // Group by day and screen_id
        $grouped = [];
        $totalHits = 0;
        $totalDurationSeconds = 0;
        $distinctDisplays = [];

        foreach ($rawRows as $r) {
            $key = $r->day . '_' . $r->screen_id;
            $media = $mediaMap->get($r->media_id);

            // Determine precise duration based on actual configured/trimmed seconds
            $dur = null;
            if (! empty($r->playlist_id)) {
                $pi = $playlistItems->get($r->playlist_id . '_' . $r->media_id)?->first();
                if ($pi) {
                    $dur = $pi->playbackDuration();
                }
            }

            if ($dur === null || $dur <= 0) {
                if ($media && $media->effectiveDuration()) {
                    $dur = (int) round($media->effectiveDuration());
                } elseif ($media && ! empty($media->duration_seconds) && (int) $media->duration_seconds > 0) {
                    $dur = (int) $media->duration_seconds;
                } else {
                    $dur = $defaultImgDuration;
                }
            }

            $rowSec = (int) $r->count * $dur;
            $totalHits += (int) $r->count;
            $totalDurationSeconds += $rowSec;
            $distinctDisplays[$r->screen_id] = true;

            if (!isset($grouped[$key])) {
                $screen = $screensMap->get($r->screen_id);
                $displayName = $screen ? ($screen->screen_name . ' (' . $screen->screen_code . ')') : 'Display #' . $r->screen_id;

                $grouped[$key] = [
                    'day' => $r->day,
                    'display' => $displayName,
                    'screen_id' => $r->screen_id,
                    'count' => 0,
                    'duration_seconds' => 0,
                ];
            }

            $grouped[$key]['count'] += (int)$r->count;
            $grouped[$key]['duration_seconds'] += $rowSec;
        }

        $rows = [];
        $idx = 0;
        foreach ($grouped as $g) {
            $rows[] = [
                'index' => $idx++,
                'day' => $g['day'],
                'display' => $g['display'],
                'screen_id' => $g['screen_id'],
                'count' => $g['count'],
                'duration' => $this->formatDuration($g['duration_seconds']),
                'duration_seconds' => $g['duration_seconds'],
            ];
        }

        return [
            'report_type' => $reportType,
            'item_id' => $itemId,
            'selected_item_name' => $selectedItemName,
            'from_date' => $fromDate,
            'end_date' => $endDate,
            'total_hits' => $totalHits,
            'total_duration' => $this->formatDuration($totalDurationSeconds),
            'total_duration_seconds' => $totalDurationSeconds,
            'total_displays' => count($distinctDisplays),
            'rows' => $rows,
        ];
    }

    /**
     * Format seconds to MM:SS or HH:MM:SS
     */
    protected function formatDuration(int $seconds): string
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
        }
        return sprintf('%02d:%02d', $minutes, $secs);
    }

    /**
     * Export As CSV matching Image 4
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $todayYmd = date('Y-m-d');
        $fromDate = $this->normalizeDate($request->input('from_date'), $todayYmd);
        $endDate = $this->normalizeDate($request->input('end_date'), $todayYmd);
        $reportType = strtolower($request->input('report_type', 'media'));
        $itemId = $request->input('item_id', 'all');

        $allMedia = Media::query()->get();
        $allPlaylists = Playlist::query()->get();
        $allScreens = Screen::query()->get();

        $reportData = $this->calculateReportData($fromDate, $endDate, $reportType, $itemId, $allMedia, $allPlaylists, $allScreens);

        $filename = "report-{$reportType}-{$fromDate}.csv";

        return response()->streamDownload(function () use ($reportData) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['#', 'Day', 'Display', 'Count', 'Duration']);
            foreach ($reportData['rows'] as $r) {
                fputcsv($out, [
                    $r['index'],
                    $r['day'],
                    $r['display'],
                    $r['count'],
                    $r['duration'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Export As HTML matching Image 4
     */
    public function exportHtml(Request $request)
    {
        $todayYmd = date('Y-m-d');
        $fromDate = $this->normalizeDate($request->input('from_date'), $todayYmd);
        $endDate = $this->normalizeDate($request->input('end_date'), $todayYmd);
        $reportType = strtolower($request->input('report_type', 'media'));
        $itemId = $request->input('item_id', 'all');

        $allMedia = Media::query()->get();
        $allPlaylists = Playlist::query()->get();
        $allScreens = Screen::query()->get();

        $reportData = $this->calculateReportData($fromDate, $endDate, $reportType, $itemId, $allMedia, $allPlaylists, $allScreens);

        return view('admin.reports.export_html', [
            'reportData' => $reportData,
            'fromDate' => $fromDate,
            'endDate' => $endDate,
            'reportType' => $reportType,
        ]);
    }

    // Legacy Redirects
    public function screens(Request $request) { return redirect()->route('reports.index'); }
    public function screensCsv(Request $request): StreamedResponse { return $this->exportCsv($request); }
    public function assignments(Request $request) { return redirect()->route('reports.index'); }
    public function assignmentsCsv(Request $request): StreamedResponse { return $this->exportCsv($request); }
    public function media(Request $request) { return redirect()->route('reports.index'); }
    public function mediaCsv(Request $request): StreamedResponse { return $this->exportCsv($request); }
}
