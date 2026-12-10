// Sessions page ng admin: kinukuha ang listahan sa sessions_data.php at inilalagay sa table.
// Textcontent lang ang gamit (hindi innerHTML), para hindi makapasok ang HTML galing sa username.
(() => {
    const dataUrl = 'sessions_data.php';
    const refreshMs = 30 * 1000;

    const body = document.getElementById('sessions-body');
    const stateBox = document.getElementById('sessions-state');
    const summary = document.getElementById('sessions-summary');
    const tableWrap = document.getElementById('sessions-table-wrap');
    const cards = document.getElementById('sessions-cards');
    const refreshButton = document.getElementById('sessions-refresh');
    const searchInput = document.getElementById('sessions-search');
    let isLoading = false;
    let latestData = null;

    // Ipakita ang loading / empty / error message at itago ang table
    function showState(kind, text, withRetry) {
        stateBox.className = 'alert alert-' + kind;
        stateBox.textContent = text;

        if (withRetry) {
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'btn btn-sm btn-outline-danger ms-3';
            retry.textContent = 'Try again';
            retry.addEventListener('click', () => loadSessions(true));
            stateBox.appendChild(retry);
        }

        tableWrap.classList.add('d-none');
        cards.classList.add('d-none');
        summary.classList.add('d-none');
    }

    function formatDuration(totalSeconds) {
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;

        if (hours > 0) return hours + 'h ' + minutes + 'm';
        if (minutes > 0) return minutes + 'm ' + seconds + 's';
        return seconds + 's';
    }

    function addCell(row, text) {
        const cell = document.createElement('td');
        cell.textContent = text;
        row.appendChild(cell);
        return cell;
    }

    function renderSessions(data, isSearchResult = false, totalRecentSessions = data.sessions.length) {
        body.replaceChildren();
        cards.replaceChildren();

        if (data.sessions.length === 0) {
            showState('secondary', isSearchResult && totalRecentSessions > 0 ? 'No sessions match your search.' : 'No sessions recorded yet. They appear here after someone logs in.', false);
            return;
        }

        data.sessions.forEach((item) => {
            const row = document.createElement('tr');
            addCell(row, String(item.id));
            addCell(row, item.username);

            const roleCell = addCell(row, '');
            const roleBadge = document.createElement('span');
            roleBadge.className = 'badge sn-role-' + item.role;
            roleBadge.textContent = item.role;
            roleCell.appendChild(roleBadge);

            addCell(row, item.timein);
            addCell(row, item.timeout === null ? '-' : item.timeout);
            addCell(row, formatDuration(item.duration_seconds));
            addCell(row, item.auto_logout_seconds === null ? 'Not applied' : (item.auto_logout_seconds / 60) + ' min idle');

            const statusCell = addCell(row, '');
            const statusBadge = document.createElement('span');
            statusBadge.className = 'badge ' + (item.state === 'active' ? 'sn-status-active' : 'sn-status-ended');
            statusBadge.textContent = item.state === 'active' ? 'Active' : 'Ended';
            statusCell.appendChild(statusBadge);

            body.appendChild(row);

            const card = document.createElement('article');
            card.className = 'card session-card';
            const cardBody = document.createElement('div');
            cardBody.className = 'card-body';
            const cardHeading = document.createElement('div');
            cardHeading.className = 'd-flex justify-content-between align-items-start gap-2 mb-3';
            const heading = document.createElement('h2');
            heading.className = 'h6 flex-grow-1 text-break mb-0';
            heading.textContent = 'Session #' + item.id + ' · ' + item.username;
            const cardStatus = document.createElement('span');
            cardStatus.className = 'badge ' + (item.state === 'active' ? 'sn-status-active' : 'sn-status-ended');
            cardStatus.textContent = item.state === 'active' ? 'Active' : 'Ended';
            cardHeading.append(heading, cardStatus);
            cardBody.appendChild(cardHeading);

            const details = document.createElement('dl');
            details.className = 'session-card-details mb-0';
            [
                ['Role', item.role],
                ['Login time', item.timein],
                ['Logout / expired at', item.timeout === null ? '-' : item.timeout],
                ['Duration', formatDuration(item.duration_seconds)],
                ['Auto logout', item.auto_logout_seconds === null ? 'Not applied' : (item.auto_logout_seconds / 60) + ' min idle']
            ].forEach(([label, value]) => {
                const term = document.createElement('dt');
                term.textContent = label;
                const description = document.createElement('dd');
                description.textContent = String(value);
                details.append(term, description);
            });
            cardBody.appendChild(details);
            card.appendChild(cardBody);
            cards.appendChild(card);
        });

        stateBox.className = 'd-none';
        stateBox.textContent = '';
        const resultCount = data.sessions.length;
        const resultSummary = isSearchResult
            ? resultCount + ' matching ' + (resultCount === 1 ? 'record' : 'records') + ' among ' + totalRecentSessions + ' recent records.'
            : resultCount + ' recent ' + (resultCount === 1 ? 'record' : 'records') + ' shown.';
        summary.textContent = data.active_count + ' active sessions overall; ' + resultSummary + ' Updated ' + data.generated_at + '.';
        summary.classList.remove('d-none');
        tableWrap.classList.remove('d-none');
        cards.classList.remove('d-none');
    }

    function applySessionSearch() {
        if (latestData === null) return;
        const query = searchInput.value.trim().toLocaleLowerCase();
        const filteredSessions = latestData.sessions.filter((item) => {
            const autoLogout = item.auto_logout_seconds === null ? 'not applied' : (item.auto_logout_seconds / 60) + ' min idle';
            const searchableText = [
                item.id,
                item.username,
                item.role,
                item.timein,
                item.timeout ?? '',
                formatDuration(item.duration_seconds),
                autoLogout,
                item.state === 'active' ? 'active' : 'ended'
            ].join(' ').toLocaleLowerCase();
            return searchableText.includes(query);
        });
        renderSessions({ ...latestData, sessions: filteredSessions }, query !== '', latestData.sessions.length);
    }

    // showLoading = false kapag auto-refresh, para hindi kumukurap ang table
    async function loadSessions(showLoading) {
        if (isLoading) return;
        isLoading = true;
        refreshButton.disabled = true;

        if (showLoading) {
            latestData = null;
            showState('info', 'Loading sessions...', false);
        }

        try {
            const response = await fetch(dataUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' }
            });

            // Expired na ang session ng admin, balik sa login
            if (response.status === 401) {
                window.location.replace('../login.php?expired=1');
                return;
            }
            if (response.status === 403) {
                showState('danger', 'You are not allowed to view this page.', false);
                return;
            }
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const data = await response.json();
            if (data.status !== 'ok' || !Array.isArray(data.sessions)) {
                throw new Error('Unexpected response');
            }
            latestData = data;
            applySessionSearch();
        } catch (error) {
            console.error('Unable to load sessions.', error);
            latestData = null;
            showState('danger', 'Sessions could not be loaded. Check your connection and try again.', true);
        } finally {
            isLoading = false;
            refreshButton.disabled = false;
        }
    }

    refreshButton.addEventListener('click', () => loadSessions(true));
    searchInput.addEventListener('input', applySessionSearch);

    // Auto-refresh, pero hindi kapag nakatago ang tab. Hindi ito nagpapahaba ng session (tingnan ang sessions_data.php)
    setInterval(() => {
        if (!document.hidden) loadSessions(false);
    }, refreshMs);

    loadSessions(true);
})();
