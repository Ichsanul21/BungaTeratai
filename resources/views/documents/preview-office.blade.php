<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pratinjau {{ $fileName }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #F5F7FA; color: #111827; font-family: "Segoe UI", system-ui, -apple-system, Arial, sans-serif; font-size: 13px; line-height: 1.5; }
        .wrap { padding: 14px; }
        .doc-name { margin: 0 0 8px; font-size: 15px; font-weight: 600; color: #111827; }
        .meta { display: flex; flex-wrap: wrap; gap: 6px 18px; padding: 10px 12px; border: 1px solid #E3E8F0; border-radius: 10px; background: #fff; margin-bottom: 12px; }
        .meta span { color: #5B6474; }
        .meta b { color: #111827; font-weight: 600; }
        .sheet { background: #fff; border: 1px solid #E3E8F0; border-radius: 10px; padding: 18px 20px; }
        .sheet h1 { font-size: 15px; margin: 0 0 12px; color: #111827; }
        .sheet p { margin: 0 0 8px; white-space: pre-wrap; word-break: break-word; }
        .sheet table { width: 100%; border-collapse: collapse; font-size: 11.5px; }
        .sheet th, .sheet td { border: 1px solid #E3E8F0; padding: 5px 7px; text-align: left; vertical-align: top; word-break: break-word; }
        .sheet th { background: #F5F7FA; font-weight: 600; color: #374151; }
        .sheet tr:nth-child(even) td { background: #FAFBFC; }
        .slide { border: 1px solid #E3E8F0; border-radius: 8px; padding: 12px 14px; margin-bottom: 10px; background: #FCFCFD; }
        .slide .no { font-size: 10px; text-transform: uppercase; letter-spacing: .12em; color: #5B6474; margin-bottom: 4px; }
        .slide h2 { font-size: 13px; margin: 0 0 6px; }
        .slide ul { margin: 0; padding-left: 18px; }
        .slide li { margin-bottom: 3px; }
        .empty { padding: 28px 16px; text-align: center; color: #5B6474; }
        .fallback { text-align: center; padding: 32px 16px; }
        .fallback p { margin: 0 0 12px; color: #5B6474; }
        .fallback a { display: inline-block; background: #BA0C2F; color: #fff; text-decoration: none; padding: 8px 14px; border-radius: 8px; font-weight: 600; }
        .note { margin-top: 12px; font-size: 11px; color: #5B6474; }
        .sheet-scroll { overflow-x: auto; }
    </style>
</head>
<body>
<div class="wrap">
    <h1 class="doc-name">{{ $document->document_name }}</h1>
    <div class="meta">
        <span>Berkas: <b>{{ $fileName }}</b></span>
        <span>Tipe: <b>{{ $typeLabel }}</b></span>
        @if ($fileSize !== null)
            <span>Ukuran: <b>{{ $formattedSize }}</b></span>
        @endif
        <span>Pemilik: <b>{{ $ownerName }}</b></span>
        @if ($documentDate)
            <span>Tanggal: <b>{{ $documentDate }}</b></span>
        @endif
        <span>Kategori: <b>{{ $categoryName }}</b></span>
    </div>

    @if (! $preview['supported'])
        <div class="sheet fallback">
            <p>{{ $preview['message'] ?? 'Pratinjau tidak tersedia untuk berkas ini.' }}</p>
            <a href="{{ route('documents.download', $document->id) }}" target="_blank" rel="noreferrer">Unduh Berkas</a>
        </div>
    @elseif ($preview['kind'] === 'word')
        <div class="sheet">
            @forelse ($preview['paragraphs'] as $paragraph)
                <p>{{ $paragraph }}</p>
            @empty
                <div class="empty">Tidak ada teks yang dapat ditampilkan dari dokumen Word ini.</div>
            @endforelse
        </div>
        <p class="note">Pratinjau menampilkan teks isi dokumen. Tata letak, gambar, dan tabel lengkap tersedia setelah berkas diunduh.</p>
    @elseif ($preview['kind'] === 'excel')
        <div class="sheet">
            <h1>Sheet: {{ $preview['sheet_name'] ?? 'Utama' }}</h1>
            @if (! empty($preview['rows']))
                <div class="sheet-scroll">
                    <table>
                        <tbody>
                        @foreach ($preview['rows'] as $index => $row)
                            <tr>
                                @foreach ($row as $cell)
                                    @if ($index === 0)
                                        <th>{{ $cell }}</th>
                                    @else
                                        <td>{{ $cell }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="note">Pratinjau dibatasi maksimal 200 baris dan 30 kolom pertama dari sheet aktif.</p>
            @else
                <div class="empty">Sheet aktif tidak memiliki data untuk ditampilkan.</div>
            @endif
        </div>
    @elseif ($preview['kind'] === 'powerpoint')
        @forelse ($preview['slides'] as $slide)
            <div class="slide">
                <div class="no">Slide {{ $loop->iteration }}</div>
                <h2>{{ $slide['title'] }}</h2>
                @if (count($slide['lines']) > 1)
                    <ul>
                        @foreach (array_slice($slide['lines'], 1) as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @empty
            <div class="sheet empty">Tidak ada teks yang dapat ditampilkan dari presentasi ini.</div>
        @endforelse
        <p class="note">Pratinjau menampilkan teks per slide. Grafik dan gambar tersedia setelah berkas diunduh.</p>
    @endif
</div>
</body>
</html>
