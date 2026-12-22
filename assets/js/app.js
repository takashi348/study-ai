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
});
