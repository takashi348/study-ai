/**
 * StudyMate - Lightweight UI interactions (no dependencies)
 */

document.addEventListener('DOMContentLoaded', () => {
    // Theme toggle (dark / light), persisted in localStorage
    const themeToggle = document.querySelector('[data-theme-toggle]');
    if (themeToggle) {
        const updateThemeLabel = (theme) => {
            const label = theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
            themeToggle.setAttribute('aria-label', label);
            themeToggle.setAttribute('title', label);
        };

        const currentTheme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        updateThemeLabel(currentTheme);

        themeToggle.addEventListener('click', () => {
            const active = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
            const next = active === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', next);
            try {
                localStorage.setItem('studymate-theme', next);
            } catch (e) {
                // Ignore storage quota/privacy errors.
            }
            updateThemeLabel(next);
        });
    }

    // Mobile navigation drawer toggle
    const navToggle = document.getElementById('navToggle');
    const navMenu = document.getElementById('navMenu');

    if (navToggle && navMenu) {
        navToggle.addEventListener('click', () => {
            const isOpen = navMenu.classList.toggle('is-open');
            navToggle.setAttribute('aria-expanded', String(isOpen));
        });
    }

    // Show / hide password buttons
    document.querySelectorAll('[data-toggle-password]').forEach((button) => {
        button.addEventListener('click', () => {
            const targetId = button.getAttribute('data-toggle-password');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }

            const showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            button.textContent = showing ? 'Show' : 'Hide';
            button.setAttribute(
                'aria-label',
                showing ? 'Show password' : 'Hide password'
            );
        });
    });

    // Dismissible flash alerts
    document.querySelectorAll('[data-flash] .alert-close').forEach((btn) => {
        btn.addEventListener('click', () => {
            const alert = btn.closest('[data-flash]');
            if (alert) {
                alert.remove();
            }
        });
    });

    // Confirmation prompt for destructive forms
    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const message = form.getAttribute('data-confirm') || 'Are you sure?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    // Loading state for slower POST actions (e.g., AI quiz generation)
    document.querySelectorAll('form[data-loading-text]').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');
            if (!button) {
                return;
            }
            const loadingText = form.getAttribute('data-loading-text');
            button.disabled = true;
            if (loadingText) {
                button.textContent = loadingText;
            }
        });
    });

    // Automatic file upload & text extraction on note creation
    const fileInput = document.querySelector('[data-auto-extract-url]');
    if (fileInput) {
        const statusEl = document.querySelector('[data-upload-status]');
        const titleInput = document.getElementById('title');
        const subjectInput = document.getElementById('subject');
        const contentInput = document.getElementById('content');
        const extractUrl = fileInput.getAttribute('data-auto-extract-url') || '';
        const csrfToken = fileInput.getAttribute('data-csrf-token') || '';

        const setStatus = (type, message) => {
            if (!statusEl) return;
            statusEl.hidden = false;
            statusEl.className = `upload-status is-${type}`;
            statusEl.textContent = '';

            if (type === 'loading') {
                const spinner = document.createElement('span');
                spinner.className = 'upload-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                statusEl.appendChild(spinner);
            }

            const textNode = document.createElement('span');
            textNode.textContent = message;
            statusEl.appendChild(textNode);
        };

        fileInput.addEventListener('change', async () => {
            const file = fileInput.files && fileInput.files[0];
            if (!file || !extractUrl) return;

            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('note_file', file);
            if (subjectInput && subjectInput.value.trim() !== '') {
                formData.append('subject', subjectInput.value.trim());
            }

            fileInput.disabled = true;
            setStatus('loading', 'AI is scanning your file...');

            try {
                const response = await fetch(extractUrl, {
                    method: 'POST',
                    body: formData,
                });

                const data = await response.json().catch(() => null);

                if (!response.ok || !data || !data.ok) {
                    const errMsg = (data && data.error)
                        ? data.error
                        : 'Could not scan this file. Please try again.';
                    setStatus('error', errMsg);
                    return;
                }

                if (contentInput) {
                    contentInput.value = data.text || '';
                }

                if (titleInput && titleInput.value.trim() === '' && data.suggested_title) {
                    titleInput.value = data.suggested_title;
                }

                setStatus(
                    'success',
                    `Study note generated from your ${data.file_type || 'uploaded'} file. Review and edit it below before saving.`
                );
            } catch (err) {
                setStatus('error', 'Network error while uploading your file. Please try again.');
            } finally {
                fileInput.disabled = false;
                fileInput.value = '';
            }
        });
    }

    // Interactive quiz taker (one-at-a-time or all-at-once mode)
    const quizForm = document.querySelector('[data-quiz-form]');
    if (quizForm) {
        const steps = Array.from(quizForm.querySelectorAll('.quiz-step'));
        const total = steps.length;
        const modeInput = quizForm.querySelector('[data-mode-input]');
        const modeButtons = Array.from(document.querySelectorAll('[data-mode-btn]'));
        const prevBtn = quizForm.querySelector('[data-prev-btn]');
        const nextBtn = quizForm.querySelector('[data-next-btn]');
        const submitBtn = quizForm.querySelector('[data-submit-btn]');
        const progressLabel = quizForm.querySelector('[data-progress-label]');
        const answeredLabel = quizForm.querySelector('[data-answered-label]');
        const progressFill = quizForm.querySelector('[data-progress-fill]');

        let currentIndex = 0;

        const countAnswered = () => steps.filter((step) => {
            if (step.querySelector('.quiz-radio:checked')) return true;
            const textInput = step.querySelector('[data-answer-input]');
            return Boolean(textInput && textInput.value.trim() !== '');
        }).length;

        const render = () => {
            const mode = quizForm.getAttribute('data-mode') === 'all' ? 'all' : 'single';
            const answered = countAnswered();

            if (modeInput) {
                modeInput.value = mode;
            }

            modeButtons.forEach((btn) => {
                btn.classList.toggle('is-active', btn.getAttribute('data-mode-btn') === mode);
            });

            steps.forEach((step, idx) => {
                step.classList.toggle('is-current', idx === currentIndex);
            });

            if (answeredLabel) {
                answeredLabel.textContent = `${answered} / ${total} answered`;
            }

            if (mode === 'all') {
                if (progressLabel) {
                    progressLabel.textContent = `Showing all ${total} questions`;
                }
                if (progressFill) {
                    progressFill.style.width = `${total > 0 ? (answered / total) * 100 : 0}%`;
                }
                if (prevBtn) prevBtn.style.display = 'none';
                if (nextBtn) nextBtn.style.display = 'none';
                if (submitBtn) submitBtn.style.display = '';
            } else {
                if (progressLabel) {
                    progressLabel.textContent = `Question ${currentIndex + 1} of ${total}`;
                }
                if (progressFill) {
                    progressFill.style.width = `${total > 0 ? ((currentIndex + 1) / total) * 100 : 0}%`;
                }
                if (prevBtn) {
                    prevBtn.style.display = '';
                    prevBtn.disabled = currentIndex === 0;
                }
                const isLast = currentIndex === total - 1;
                if (nextBtn) nextBtn.style.display = isLast ? 'none' : '';
                if (submitBtn) submitBtn.style.display = isLast ? '' : 'none';
            }
        };

        modeButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const nextMode = btn.getAttribute('data-mode-btn') === 'all' ? 'all' : 'single';
                quizForm.setAttribute('data-mode', nextMode);
                render();
            });
        });

        if (prevBtn) {
            prevBtn.addEventListener('click', () => {
                if (currentIndex > 0) {
                    currentIndex--;
                    render();
                }
            });
        }

        if (nextBtn) {
            nextBtn.addEventListener('click', () => {
                if (currentIndex < total - 1) {
                    currentIndex++;
                    render();
                }
            });
        }

        quizForm.querySelectorAll('.quiz-radio').forEach((radio) => {
            radio.addEventListener('change', () => {
                const step = radio.closest('.quiz-step');
                if (step) {
                    step.querySelectorAll('.quiz-option-choice').forEach((label) => {
                        label.classList.remove('is-selected');
                    });
                    const chosenLabel = radio.closest('.quiz-option-choice');
                    if (chosenLabel) {
                        chosenLabel.classList.add('is-selected');
                    }
                }
                render();
            });
        });

        quizForm.querySelectorAll('[data-answer-input]').forEach((input) => {
            input.addEventListener('input', render);
        });

        render();
    }

    // Custom quiz builder total counter & min/max enforcement
    const builderForm = document.querySelector('[data-quiz-builder]');
    if (builderForm) {
        const countInputs = Array.from(builderForm.querySelectorAll('[data-builder-count]'));
        const totalEl = builderForm.querySelector('[data-builder-total]');
        const hintEl = builderForm.querySelector('[data-builder-hint]');
        const submitBtn = builderForm.querySelector('[data-builder-submit]');
        const maxTotal = parseInt(builderForm.getAttribute('data-max-total') || '50', 10);

        const updateBuilderTotal = () => {
            let total = 0;
            countInputs.forEach((input) => {
                const n = parseInt(input.value, 10);
                total += Number.isFinite(n) && n > 0 ? n : 0;
            });

            if (totalEl) {
                totalEl.innerHTML = '';
                totalEl.appendChild(document.createTextNode('Total: '));
                const strong = document.createElement('strong');
                strong.textContent = String(total);
                totalEl.appendChild(strong);
                totalEl.appendChild(document.createTextNode(` / ${maxTotal}`));
                totalEl.classList.toggle('is-invalid', total < 1 || total > maxTotal);
            }

            if (submitBtn) {
                submitBtn.disabled = total < 1 || total > maxTotal;
            }

            if (hintEl) {
                if (total < 1) {
                    hintEl.textContent = 'Add at least 1 question to generate a quiz.';
                } else if (total > maxTotal) {
                    hintEl.textContent = `Maximum is ${maxTotal} questions per quiz (currently ${total}).`;
                } else {
                    hintEl.textContent = 'Generated in batches of up to 10 questions per type. Larger quizzes take a little longer.';
                }
            }
        };

        countInputs.forEach((input) => {
            input.addEventListener('input', updateBuilderTotal);
        });
        updateBuilderTotal();
    }

    // Interactive 3D flashcard deck controller
    const flashcardApp = document.querySelector('[data-flashcard-app]');
    if (flashcardApp) {
        const cards = Array.from(flashcardApp.querySelectorAll('[data-flashcard]'));
        const total = cards.length;
        const counterEl = flashcardApp.querySelector('[data-fc-counter]');
        const sideLabelEl = flashcardApp.querySelector('[data-fc-side-label]');
        const progressEl = flashcardApp.querySelector('[data-fc-progress]');
        const prevBtn = flashcardApp.querySelector('[data-fc-prev]');
        const nextBtn = flashcardApp.querySelector('[data-fc-next]');
        const shuffleBtn = flashcardApp.querySelector('[data-fc-shuffle]');
        const flipView = flashcardApp.querySelector('[data-fc-flip-view]');
        const listView = flashcardApp.querySelector('[data-fc-list-view]');
        const modeBtns = Array.from(document.querySelectorAll('[data-fc-mode]'));

        let order = cards.map((_, i) => i);
        let pos = 0;

        const currentCard = () => cards[order[pos]];

        const renderDeck = () => {
            cards.forEach((card) => {
                card.classList.remove('is-current');
            });

            const active = currentCard();
            if (active) {
                active.classList.add('is-current');
            }

            if (counterEl) {
                counterEl.textContent = `Card ${pos + 1} of ${total}`;
            }

            if (sideLabelEl) {
                sideLabelEl.textContent = active && active.classList.contains('is-flipped') ? 'Definition' : 'Term';
            }

            if (progressEl) {
                progressEl.style.width = `${total > 0 ? ((pos + 1) / total) * 100 : 0}%`;
            }

            if (prevBtn) prevBtn.disabled = pos === 0;
            if (nextBtn) nextBtn.disabled = pos === total - 1;
        };

        const flipCurrent = () => {
            const active = currentCard();
            if (!active) return;
            active.classList.toggle('is-flipped');
            renderDeck();
        };

        const goTo = (nextPos) => {
            if (nextPos < 0 || nextPos >= total) return;
            const prev = currentCard();
            if (prev) prev.classList.remove('is-flipped');
            pos = nextPos;
            renderDeck();
        };

        cards.forEach((card) => {
            card.addEventListener('click', flipCurrent);
            card.addEventListener('keydown', (event) => {
                if (event.key === ' ' || event.key === 'Enter') {
                    event.preventDefault();
                    flipCurrent();
                }
            });
        });

        if (prevBtn) prevBtn.addEventListener('click', () => goTo(pos - 1));
        if (nextBtn) nextBtn.addEventListener('click', () => goTo(pos + 1));

        if (shuffleBtn) {
            shuffleBtn.addEventListener('click', () => {
                for (let i = order.length - 1; i > 0; i--) {
                    const j = Math.floor(Math.random() * (i + 1));
                    [order[i], order[j]] = [order[j], order[i]];
                }
                cards.forEach((card) => card.classList.remove('is-flipped'));
                pos = 0;
                renderDeck();
            });
        }

        modeBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                const mode = btn.getAttribute('data-fc-mode') === 'list' ? 'list' : 'flip';
                flashcardApp.setAttribute('data-mode', mode);
                modeBtns.forEach((b) => b.classList.toggle('is-active', b === btn));
                if (flipView) flipView.hidden = mode !== 'flip';
                if (listView) listView.hidden = mode !== 'list';
            });
        });

        document.addEventListener('keydown', (event) => {
            if (flashcardApp.getAttribute('data-mode') !== 'flip') return;
            const tag = (event.target && event.target.tagName) ? event.target.tagName.toLowerCase() : '';
            if (tag === 'input' || tag === 'textarea' || tag === 'button') return;

            if (event.key === 'ArrowLeft') {
                goTo(pos - 1);
            } else if (event.key === 'ArrowRight') {
                goTo(pos + 1);
            } else if (event.key === ' ') {
                event.preventDefault();
                flipCurrent();
            }
        });

        renderDeck();
    }

    // "Explain simply" panel on note view
    const explainBtn = document.querySelector('[data-explain-btn]');
    const explainPanel = document.querySelector('[data-explain-panel]');
    if (explainBtn && explainPanel) {
        const statusEl = explainPanel.querySelector('[data-explain-status]');
        const resultEl = explainPanel.querySelector('[data-explain-result]');
        const actionsEl = explainPanel.querySelector('[data-explain-actions]');
        const saveBtn = explainPanel.querySelector('[data-explain-save]');
        const retryBtn = explainPanel.querySelector('[data-explain-retry]');
        const closeBtn = explainPanel.querySelector('[data-explain-close]');
        const noteContentEl = document.querySelector('[data-note-content]');

        const explainUrl = explainBtn.getAttribute('data-explain-url') || '';
        const noteId = explainBtn.getAttribute('data-note-id') || '';
        const csrfToken = explainBtn.getAttribute('data-csrf-token') || '';
        let latestExplanation = '';

        const renderPlainTextWithBreaks = (el, text) => {
            el.textContent = '';
            const lines = String(text).split(/\r?\n/);
            lines.forEach((line, idx) => {
                el.appendChild(document.createTextNode(line));
                if (idx < lines.length - 1) {
                    el.appendChild(document.createElement('br'));
                }
            });
        };

        const setExplainStatus = (type, message) => {
            if (!statusEl) return;
            statusEl.hidden = false;
            statusEl.className = `upload-status is-${type}`;
            statusEl.textContent = '';
            if (type === 'loading') {
                const spinner = document.createElement('span');
                spinner.className = 'upload-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                statusEl.appendChild(spinner);
            }
            const span = document.createElement('span');
            span.textContent = message;
            statusEl.appendChild(span);
        };

        const runExplain = async () => {
            if (!explainUrl || !noteId) return;
            explainPanel.hidden = false;
            if (resultEl) resultEl.hidden = true;
            if (actionsEl) actionsEl.hidden = true;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save to Note';
            }
            explainBtn.disabled = true;
            setExplainStatus('loading', 'Creating a simple explanation...');

            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('note_id', noteId);
            formData.append('action', 'explain');

            try {
                const res = await fetch(explainUrl, { method: 'POST', body: formData });
                const data = await res.json().catch(() => null);
                if (!res.ok || !data || !data.ok) {
                    setExplainStatus('error', (data && data.error) ? data.error : 'Could not generate an explanation. Please try again.');
                    return;
                }

                latestExplanation = data.explanation || '';
                if (statusEl) statusEl.hidden = true;
                if (resultEl) {
                    renderPlainTextWithBreaks(resultEl, latestExplanation);
                    resultEl.hidden = false;
                }
                if (actionsEl) actionsEl.hidden = false;
            } catch (err) {
                setExplainStatus('error', 'Network error while contacting Gemini. Please try again.');
            } finally {
                explainBtn.disabled = false;
            }
        };

        explainBtn.addEventListener('click', runExplain);
        if (retryBtn) retryBtn.addEventListener('click', runExplain);
        if (closeBtn) closeBtn.addEventListener('click', () => { explainPanel.hidden = true; });

        if (saveBtn) {
            saveBtn.addEventListener('click', async () => {
                if (!latestExplanation) return;
                saveBtn.disabled = true;
                saveBtn.textContent = 'Saving...';

                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('note_id', noteId);
                formData.append('action', 'save');
                formData.append('explanation', latestExplanation);

                try {
                    const res = await fetch(explainUrl, { method: 'POST', body: formData });
                    const data = await res.json().catch(() => null);
                    if (!res.ok || !data || !data.ok) {
                        saveBtn.disabled = false;
                        saveBtn.textContent = 'Save to Note';
                        setExplainStatus('error', (data && data.error) ? data.error : 'Could not save to your note.');
                        return;
                    }

                    if (noteContentEl && data.content) {
                        renderPlainTextWithBreaks(noteContentEl, data.content);
                    }
                    saveBtn.textContent = 'Saved to Note';
                    setExplainStatus('success', data.message || 'Simple explanation saved to your note.');
                } catch (err) {
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save to Note';
                    setExplainStatus('error', 'Network error while saving. Please try again.');
                }
            });
        }
    }

    // Apply dynamic progress bar widths from data attributes (avoids inline styles in PHP)
    document.querySelectorAll('[data-progress-width]').forEach((bar) => {
        const value = parseFloat(bar.getAttribute('data-progress-width') || '0');
        if (Number.isFinite(value)) {
            const clamped = Math.max(0, Math.min(100, value));
            bar.style.width = `${clamped}%`;
        }
    });

    // "Chat with this note" floating widget controller
    const chatWidget = document.querySelector('[data-chat-widget]');
    if (chatWidget) {
        const chatUrl = chatWidget.getAttribute('data-chat-url') || '';
        const noteId = chatWidget.getAttribute('data-note-id') || '';
        const csrfToken = chatWidget.getAttribute('data-csrf-token') || '';
        const panelEl = chatWidget.querySelector('[data-chat-panel]');
        const fabBtn = chatWidget.querySelector('[data-chat-fab]');
        const closeBtn = chatWidget.querySelector('[data-chat-close]');
        const messagesEl = chatWidget.querySelector('[data-chat-messages]');
        const emptyEl = chatWidget.querySelector('[data-chat-empty]');
        const statusEl = chatWidget.querySelector('[data-chat-status]');
        const formEl = chatWidget.querySelector('[data-chat-form]');
        const inputEl = chatWidget.querySelector('[data-chat-input]');
        const sendBtn = chatWidget.querySelector('[data-chat-send]');
        const clearBtn = chatWidget.querySelector('[data-chat-clear]');
        const openStateKey = `studymate-chat-open-${noteId}`;

        const scrollToBottom = () => {
            if (messagesEl) {
                messagesEl.scrollTop = messagesEl.scrollHeight;
            }
        };

        const setPanelOpen = (isOpen, focusInput = false) => {
            if (!panelEl || !fabBtn) return;
            panelEl.hidden = !isOpen;
            chatWidget.classList.toggle('is-open', isOpen);
            fabBtn.setAttribute('aria-expanded', String(isOpen));
            fabBtn.setAttribute('aria-label', isOpen ? 'Close chat with this note' : 'Open chat with this note');
            try {
                sessionStorage.setItem(openStateKey, isOpen ? '1' : '0');
            } catch (e) {
                // Ignore storage errors.
            }
            if (isOpen) {
                scrollToBottom();
                if (focusInput && inputEl) {
                    inputEl.focus();
                }
            }
        };

        // Restore open/closed state while staying on this note page
        try {
            if (sessionStorage.getItem(openStateKey) === '1') {
                setPanelOpen(true, false);
            }
        } catch (e) {
            // Ignore storage errors.
        }

        if (fabBtn) {
            fabBtn.addEventListener('click', () => {
                const currentlyOpen = chatWidget.classList.contains('is-open');
                setPanelOpen(!currentlyOpen, !currentlyOpen);
            });
        }

        if (closeBtn) {
            closeBtn.addEventListener('click', () => setPanelOpen(false, false));
        }

        const clearChatStatus = () => {
            if (!statusEl) return;
            statusEl.hidden = true;
            statusEl.className = 'upload-status chat-status';
            statusEl.textContent = '';
        };

        const setChatStatus = (type, message) => {
            if (!statusEl) return;
            statusEl.hidden = false;
            statusEl.className = `upload-status chat-status is-${type}`;
            statusEl.textContent = '';
            if (type === 'loading') {
                const spinner = document.createElement('span');
                spinner.className = 'upload-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                statusEl.appendChild(spinner);
            }
            const span = document.createElement('span');
            span.textContent = message;
            statusEl.appendChild(span);
        };

        const appendBubble = (role, text, timeLabel) => {
            if (!messagesEl) return;
            const cleanText = String(text || '').trim();
            if (!cleanText) return;

            if (emptyEl) emptyEl.hidden = true;
            if (clearBtn) clearBtn.hidden = false;

            const isUser = role === 'user';
            const row = document.createElement('div');
            row.className = `chat-bubble-row ${isUser ? 'is-user' : 'is-assistant'}`;

            const bubble = document.createElement('div');
            bubble.className = `chat-bubble ${isUser ? 'chat-bubble-user' : 'chat-bubble-assistant'}`;

            const body = document.createElement('div');
            body.className = 'chat-bubble-text';
            const lines = cleanText.split(/\r?\n/);
            lines.forEach((line, idx) => {
                body.appendChild(document.createTextNode(line));
                if (idx < lines.length - 1) {
                    body.appendChild(document.createElement('br'));
                }
            });

            const meta = document.createElement('span');
            meta.className = 'chat-bubble-meta';
            meta.textContent = `${isUser ? 'You' : 'StudyMate'} · ${timeLabel || 'Just now'}`;

            bubble.appendChild(body);
            bubble.appendChild(meta);
            row.appendChild(bubble);
            messagesEl.appendChild(row);
            scrollToBottom();
        };

        if (formEl && inputEl && sendBtn) {
            let inFlight = false;

            formEl.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (inFlight) return;

                const question = inputEl.value.trim();
                if (!question || !chatUrl || !noteId) return;

                inFlight = true;
                inputEl.disabled = true;
                sendBtn.disabled = true;
                sendBtn.textContent = 'Sending...';
                setChatStatus('loading', 'Searching this note...');

                const controller = new AbortController();
                const timeoutId = window.setTimeout(() => controller.abort(), 35000);

                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('note_id', noteId);
                formData.append('action', 'ask');
                formData.append('message', question);

                let errorMessage = '';

                try {
                    const res = await fetch(chatUrl, {
                        method: 'POST',
                        body: formData,
                        signal: controller.signal,
                    });
                    const data = await res.json().catch(() => null);

                    if (!res.ok || !data || !data.ok) {
                        errorMessage = (data && data.error)
                            ? data.error
                            : 'Could not answer your question. Please try again.';
                        return;
                    }

                    appendBubble('user', data.user_message || question, data.timestamp);
                    appendBubble('assistant', data.assistant_message || '', data.timestamp);
                    inputEl.value = '';
                } catch (err) {
                    errorMessage = (err && err.name === 'AbortError')
                        ? 'The request timed out. Please try asking again.'
                        : 'Network error while contacting Gemini. Please try again.';
                } finally {
                    window.clearTimeout(timeoutId);
                    inFlight = false;
                    if (errorMessage) {
                        setChatStatus('error', errorMessage);
                    } else {
                        clearChatStatus();
                    }
                    inputEl.disabled = false;
                    sendBtn.disabled = false;
                    sendBtn.textContent = 'Send';
                    inputEl.focus();
                }
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', async () => {
                if (!window.confirm('Clear all chat messages for this note?')) return;
                clearBtn.disabled = true;
                let errorMessage = '';

                const formData = new FormData();
                formData.append('csrf_token', csrfToken);
                formData.append('note_id', noteId);
                formData.append('action', 'clear');

                try {
                    const res = await fetch(chatUrl, { method: 'POST', body: formData });
                    const data = await res.json().catch(() => null);
                    if (!res.ok || !data || !data.ok) {
                        errorMessage = (data && data.error) ? data.error : 'Could not clear chat history.';
                        return;
                    }

                    if (messagesEl) {
                        messagesEl.querySelectorAll('.chat-bubble-row').forEach((row) => row.remove());
                    }
                    if (emptyEl) emptyEl.hidden = false;
                    clearBtn.hidden = true;
                } catch (err) {
                    errorMessage = 'Network error while clearing chat history.';
                } finally {
                    if (errorMessage) {
                        setChatStatus('error', errorMessage);
                    } else {
                        clearChatStatus();
                    }
                    clearBtn.disabled = false;
                }
            });
        }

        scrollToBottom();
    }

    // Register PWA service worker
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker
                .register('/study-ai/sw.js', { scope: '/study-ai/' })
                .catch((err) => {
                    console.warn('Service worker registration failed:', err);
                });
        });
    }
});
