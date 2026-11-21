INSERT IGNORE INTO cmr_fields
 (field_key, x_mm, y_mm, w_mm, h_mm, font, size_pt, align, visible)
VALUES
 ('g_u2', 72.30, 126.60, 20.10, 4.00, 'Arial 9pt', 9.00, 'left', 1);

UPDATE cmr_fields
SET x_mm = 57.20,
    y_mm = 126.60,
    w_mm = 14.10,
    h_mm = 4.00,
    font = 'Arial 9pt, centred integer',
    size_pt = 9.00,
    align = 'center',
    visible = 1
WHERE field_key = 'g_v2';
