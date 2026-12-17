CREATE TABLE IF NOT EXISTS roster_staff_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    roster_plan_id BIGINT UNSIGNED NOT NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    updated_by_admin_id INT UNSIGNED NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_staff_tasks_plan (roster_plan_id, start_time),
    KEY idx_staff_tasks_staff (staff_id),
    CONSTRAINT fk_staff_tasks_plan FOREIGN KEY (roster_plan_id) REFERENCES roster_plans(id) ON DELETE CASCADE,
    CONSTRAINT fk_staff_tasks_member FOREIGN KEY (staff_id) REFERENCES roster_staff_members(id),
    CONSTRAINT chk_staff_task_duration CHECK (start_time < end_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
