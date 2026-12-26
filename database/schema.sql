-- Study Assistant Database Schema
-- Compatible with MySQL 5.7+ / MariaDB 10.4+ (XAMPP default)

CREATE DATABASE IF NOT EXISTS study_ai
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE study_ai;

-- 1. Users table
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Notes table
CREATE TABLE IF NOT EXISTS notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    subject VARCHAR(100) DEFAULT NULL,
    content LONGTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_notes_user_id (user_id),
    CONSTRAINT fk_notes_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Quizzes table
CREATE TABLE IF NOT EXISTS quizzes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    note_id INT UNSIGNED DEFAULT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT DEFAULT NULL,
    difficulty ENUM('easy', 'medium', 'hard') NOT NULL DEFAULT 'medium',
    settings_json TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_quizzes_user_id (user_id),
    KEY idx_quizzes_note_id (note_id),
    CONSTRAINT fk_quizzes_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_quizzes_note
        FOREIGN KEY (note_id) REFERENCES notes (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Quiz questions table (supports MCQ, true/false, identification, enumeration, essay)
CREATE TABLE IF NOT EXISTS quiz_questions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quiz_id INT UNSIGNED NOT NULL,
    question_type ENUM('multiple_choice', 'true_false', 'identification', 'enumeration', 'essay') NOT NULL DEFAULT 'multiple_choice',
    question_text TEXT NOT NULL,
    option_a VARCHAR(255) DEFAULT NULL,
    option_b VARCHAR(255) DEFAULT NULL,
    option_c VARCHAR(255) DEFAULT NULL,
    option_d VARCHAR(255) DEFAULT NULL,
    correct_option ENUM('A', 'B', 'C', 'D') DEFAULT NULL,
    correct_answer TEXT DEFAULT NULL,
    accepted_answers_json TEXT DEFAULT NULL,
    model_answer TEXT DEFAULT NULL,
    grading_rubric TEXT DEFAULT NULL,
    max_points DECIMAL(6,2) NOT NULL DEFAULT 1.00,
    explanation TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_quiz_questions_quiz_id (quiz_id),
    CONSTRAINT fk_quiz_questions_quiz
        FOREIGN KEY (quiz_id) REFERENCES quizzes (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Quiz results table
CREATE TABLE IF NOT EXISTS quiz_results (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    quiz_id INT UNSIGNED NOT NULL,
    score INT UNSIGNED NOT NULL,
    total_questions INT UNSIGNED NOT NULL,
    earned_points DECIMAL(8,2) DEFAULT NULL,
    max_points DECIMAL(8,2) DEFAULT NULL,
    percentage DECIMAL(5,2) NOT NULL,
    completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_quiz_results_user_id (user_id),
    KEY idx_quiz_results_quiz_id (quiz_id),
    CONSTRAINT fk_quiz_results_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_quiz_results_quiz
        FOREIGN KEY (quiz_id) REFERENCES quizzes (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5b. Per-question quiz result answers table
CREATE TABLE IF NOT EXISTS quiz_result_answers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    result_id INT UNSIGNED NOT NULL,
    question_id INT UNSIGNED NOT NULL,
    user_answer TEXT DEFAULT NULL,
    points_earned DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    max_points DECIMAL(6,2) NOT NULL DEFAULT 1.00,
    is_correct TINYINT(1) NOT NULL DEFAULT 0,
    feedback TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_qra_result_id (result_id),
    KEY idx_qra_question_id (question_id),
    CONSTRAINT fk_qra_result
        FOREIGN KEY (result_id) REFERENCES quiz_results (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_qra_question
        FOREIGN KEY (question_id) REFERENCES quiz_questions (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Flashcard decks table
CREATE TABLE IF NOT EXISTS flashcard_decks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    note_id INT UNSIGNED DEFAULT NULL,
    title VARCHAR(200) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_flashcard_decks_user_id (user_id),
    KEY idx_flashcard_decks_note_id (note_id),
    CONSTRAINT fk_flashcard_decks_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_flashcard_decks_note
        FOREIGN KEY (note_id) REFERENCES notes (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Flashcards table (term and definition pairs)
CREATE TABLE IF NOT EXISTS flashcards (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    deck_id INT UNSIGNED NOT NULL,
    term VARCHAR(255) NOT NULL,
    definition TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_flashcards_deck_id (deck_id),
    CONSTRAINT fk_flashcards_deck
        FOREIGN KEY (deck_id) REFERENCES flashcard_decks (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Note chat messages table (per-note, per-user AI chat history)
CREATE TABLE IF NOT EXISTS note_chat_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    note_id INT UNSIGNED NOT NULL,
    role ENUM('user', 'assistant') NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ncm_user_note (user_id, note_id, id),
    CONSTRAINT fk_ncm_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_ncm_note
        FOREIGN KEY (note_id) REFERENCES notes (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
