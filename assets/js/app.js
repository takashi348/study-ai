/**
 * StudyMate - Lightweight UI interactions (no dependencies)
 */

document.addEventListener('DOMContentLoaded', () => {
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

            fileInput.disabled = true;
            setStatus('loading', 'Reading your file...');

            try {
                const response = await fetch(extractUrl, {
                    method: 'POST',
                    body: formData,
                });

                const data = await response.json().catch(() => null);

                if (!response.ok || !data || !data.ok) {
                    const errMsg = (data && data.error)
                        ? data.error
                        : 'Could not extract text from this file. Please try again.';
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
                    `Text extracted from your ${data.file_type || 'uploaded'} file. Review and edit it below before saving.`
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

        const countAnswered = () => steps.filter((step) => step.querySelector('.quiz-radio:checked')).length;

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

        render();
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
});
