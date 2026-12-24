    <!-- 4. WORK EXPERIENCE -->
    @if(!empty($tailoredCv['experiences']) && is_array($tailoredCv['experiences']))
        <div class="section">
            <h2>{{ \App\Support\CvLocale::header('experience', $currentLang) }}</h2>
            @foreach($tailoredCv['experiences'] as $exp)
                <div class="entry">
                    <div class="entry-header">
                        <span class="entry-date">{{ \App\Support\CvLocale::formatRange($exp['start_date'] ?? '', $exp['end_date'] ?? '', $currentLang) }}</span>
                        <span class="entry-title">{{ $exp['position'] ?? '' }}</span> | <span class="entry-company">{{ $exp['company'] ?? '' }}</span>
                        <div class="clear"></div>
                    </div>
                    @if(!empty($exp['bullet_points']) && is_array($exp['bullet_points']))
                        <ul>
                            @foreach($exp['bullet_points'] as $b)
                                <li>{{ is_array($b) ? ($b['content'] ?? '') : $b }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

