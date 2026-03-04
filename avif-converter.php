<?php

/**
 * Plugin Name: AVIF Image Converter
 * Description: Конвертирует изображения JPEG и PNG в формат AVIF, управляет существующими файлами и предоставляет настройки.
 * Version: 1.4.0
 * Author: Gild
 * License: GPL v2 or later
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit; // Выход, если доступ запрещен.
}

/**
 * Основной класс плагина.
 */
class AVIF_Image_Converter
{

    private $log_file = WP_CONTENT_DIR . '/avif_converter.log';

    /**
     * Конструктор.
     */
    public function __construct()
    {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_filter('wp_handle_upload', array($this, 'handle_image_upload'), 10, 1);
        add_action('delete_attachment', array($this, 'delete_avif_on_image_delete'));
        add_action('before_delete_post', array($this, 'delete_avif_on_post_delete'));
    }

    /**
     * Добавление пункта меню в админке.
     */
    public function add_admin_menu()
    {
        add_submenu_page(
            'custom-plugins',               // родительское меню "Кастомные плагины"
            'Настройки Конвертера AVIF',    // заголовок страницы <title>
            'Конвертер AVIF',               // текст в подменю
            'manage_options',               // права доступа
            'avif-converter',               // слаг страницы
            array($this, 'display_settings_page') // callback для контента страницы
        );
    }

    /**
     * Регистрация настроек.
     */
    public function register_settings()
    {
        register_setting('avif_settings_group', 'avif_compression', array(
            'type' => 'integer',
            'default' => 75,
            'sanitize_callback' => array($this, 'sanitize_compression_value'),
        ));
        register_setting('avif_settings_group', 'avif_convert_new', array(
            'type' => 'boolean',
            'default' => true,
            'sanitize_callback' => 'sanitize_text_field',
        ));
        register_setting('avif_settings_group', 'avif_conversion_folders', array(
            'type' => 'array',
            'default' => array('uploads'),
            'sanitize_callback' => array($this, 'sanitize_conversion_folders'),
        ));
    }

    /**
     * Санитизация значения качества.
     */
    public function sanitize_compression_value($value)
    {
        $value = intval($value);
        if ($value < 0) {
            return 0;
        } elseif ($value > 100) {
            return 100;
        }
        return $value;
    }

    /**
     * Санитизация массива папок.
     */
    public function sanitize_conversion_folders($value)
    {
        if (!is_array($value)) {
            return array();
        }
        $valid_folders = array('uploads', 'themes');
        return array_filter($value, function ($folder) use ($valid_folders) {
            return in_array($folder, $valid_folders);
        });
    }

    /**
     * Обработка загрузки изображения.
     */
    public function handle_image_upload($upload)
    {
        if (get_option('avif_convert_new', true)) {
            $file_path = $upload['file'];
            $file_type = mime_content_type($file_path);

            if (in_array($file_type, ['image/jpeg', 'image/png'])) {
                $avif_path = $file_path . '.avif';
                $compression = get_option('avif_compression', 75);
                $command = "avifenc -q {$compression} -j 4 " . escapeshellarg($file_path) . " " . escapeshellarg($avif_path);
                exec($command, $output, $return_var);

                if ($return_var !== 0 || !file_exists($avif_path)) {
                    $this->log("Ошибка конвертации $file_path в AVIF (Код ошибки: $return_var)");
                } else {
                    $this->log("Успешно сконвертировано $file_path в $avif_path");
                }
            }
        }
        return $upload;
    }

    /**
     * Удаление AVIF при удалении изображения.
     */
    public function delete_avif_on_image_delete($post_id)
    {
        $attached_file = get_attached_file($post_id);
        $path_info = pathinfo($attached_file);
        if (isset($path_info['extension']) && in_array(strtolower($path_info['extension']), ['jpg', 'jpeg', 'png'])) {
            // Удаление AVIF для оригинального файла
            $avif_file_path = $attached_file . '.avif';
            if (file_exists($avif_file_path)) {
                if (!unlink($avif_file_path)) {
                    $this->log("Ошибка удаления AVIF файла: $avif_file_path");
                } else {
                    $this->log("Удален AVIF файл: $avif_file_path");
                }
            }

            // Получение путей ко всем дополнительным размерам
            $metadata = wp_get_attachment_metadata($post_id);
            if ($metadata && isset($metadata['sizes'])) {
                foreach ($metadata['sizes'] as $size) {
                    $size_file = get_attached_file($post_id, true);
                    if (pathinfo($size_file, PATHINFO_EXTENSION) === $path_info['extension']) {
                        $size_file = str_replace('.' . $path_info['extension'], '-' . $size['file'], $size_file);
                        $avif_size_path = $size_file . '.avif';
                        if (file_exists($avif_size_path)) {
                            if (!unlink($avif_size_path)) {
                                $this->log("Ошибка удаления AVIF файла для размера: $avif_size_path");
                            } else {
                                $this->log("Удален AVIF файл для размера: $avif_size_path");
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Удаление AVIF при удалении поста.
     */
    public function delete_avif_on_post_delete($post_id)
    {
        if (get_post_type($post_id) === 'attachment') {
            $this->delete_avif_on_image_delete($post_id);
        }
    }

    /**
     * Отображение страницы настроек.
     */
    public function display_settings_page()
    {
        if (!current_user_can('manage_options')) {
            wp_die('У вас недостаточно прав для доступа к этой странице.');
        }

        if (isset($_POST['action'])) {
            if ($_POST['action'] === 'convert_existing_images') {
                $this->convert_existing_images();
            } elseif ($_POST['action'] === 'delete_avif_images') {
                $this->delete_avif_images();
            } elseif ($_POST['action'] === 'clear_logs') {
                $this->clear_logs();
            }
        }

?>
        <div class="wrap">
            <h1>Настройки Конвертера AVIF</h1>

            <form method="post" action="options.php">
                <?php
                settings_fields('avif_settings_group');
                ?>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row">Качество (0-100)</th>
                        <td>
                            <input type="number" name="avif_compression" value="<?php echo esc_attr(get_option('avif_compression', 75)); ?>" min="0" max="100" />
                            <p class="description">Уровень качества AVIF (0 - наименьшее, 100 - лучшее). По умолчанию: 75</p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row">Конвертировать новые изображения</th>
                        <td>
                            <input type="checkbox" name="avif_convert_new" value="1" <?php checked(get_option('avif_convert_new', true), 1); ?> />
                            <p class="description">Автоматически конвертировать загружаемые JPEG и PNG в AVIF.</p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row">Папки для конвертации</th>
                        <td>
                            <?php
                            $conversion_folders = get_option('avif_conversion_folders', array('uploads'));
                            ?>
                            <input type="checkbox" name="avif_conversion_folders[]" value="uploads" <?php checked(in_array('uploads', $conversion_folders)); ?> /> Папка загрузок<br>
                            <input type="checkbox" name="avif_conversion_folders[]" value="themes" <?php checked(in_array('themes', $conversion_folders)); ?> /> Папка шаблонов<br>
                            <p class="description">Выберите папки для конвертации существующих изображений.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить настройки'); ?>
            </form>

            <hr>
            <h2>Управление изображениями</h2>
            <form method="post" action="">
                <input type="hidden" name="action" value="convert_existing_images">
                <?php submit_button('Создать AVIF копии', 'primary'); ?>
            </form>
            <form method="post" action="">
                <input type="hidden" name="action" value="delete_avif_images">
                <?php submit_button('Удалить AVIF копии', 'secondary'); ?>
            </form>

            <hr>
            <h2>Логи</h2>
            <form method="post" action="">
                <input type="hidden" name="action" value="show_logs">
                <?php submit_button('Показать логи'); ?>
            </form>
            <form method="post" action="">
                <input type="hidden" name="action" value="clear_logs">
                <?php submit_button('Очистить логи'); ?>
            </form>
            <?php
            if (isset($_POST['action']) && $_POST['action'] === 'show_logs') {
                $this->show_logs();
            }
            ?>
        </div>
<?php
    }

    /**
     * Конвертация существующих изображений.
     */
    private function convert_existing_images()
    {
        $folders = get_option('avif_conversion_folders', array('uploads'));
        $compression = get_option('avif_compression', 75);
        $count = 0;

        foreach ($folders as $folder) {
            $path = $this->get_folder_path($folder);
            if ($path) {
                $images = $this->get_images_in_directory_recursive($path);
                $this->log("Начало обработки папки: $path");
                foreach ($images as $image_path) {
                    $avif_path = $image_path . '.avif';
                    $this->log("Проверка файла: $image_path");

                    if (!file_exists($avif_path)) {
                        $command = "avifenc -q {$compression} -j 4 " . escapeshellarg($image_path) . " " . escapeshellarg($avif_path);
                        exec($command, $output, $return_var);
                        if ($return_var === 0 && file_exists($avif_path)) {
                            $count++;
                            $this->log("Успешно сконвертировано $image_path в $avif_path");
                        } else {
                            $this->log("Ошибка конвертации $image_path в AVIF (Код ошибки: $return_var)");
                        }
                    } else {
                        $this->log("AVIF уже существует: $avif_path, пропуск");
                    }
                }
                $this->log("Завершена обработка папки: $path, сконвертировано $count файлов");
            }
        }
        add_settings_error('avif_messages', 'avif_convert_success', "Успешно перекодировано $count изображений.", 'success');
    }

    /**
     * Удаление AVIF изображений.
     */
    private function delete_avif_images()
    {
        $folders = get_option('avif_conversion_folders', array('uploads'));
        $count = 0;

        foreach ($folders as $folder) {
            $path = $this->get_folder_path($folder);
            if ($path) {
                $this->log("Начало удаления AVIF в папке: $path");
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $file) {
                    if ($file->isFile() && strtolower($file->getExtension()) === 'avif') {
                        $avif_file = $file->getPathname();
                        $this->log("Попытка удаления: $avif_file");
                        if (is_writable($avif_file)) {
                            if (unlink($avif_file)) {
                                $count++;
                                $this->log("Удален AVIF файл: $avif_file");
                            } else {
                                $this->log("Ошибка удаления AVIF файла: $avif_file (Не удалось удалить)");
                            }
                        } else {
                            $this->log("Ошибка удаления AVIF файла: $avif_file (Нет прав на удаление)");
                        }
                    }
                }
                $this->log("Завершено удаление в папке: $path, удалено $count файлов");
            }
        }
        add_settings_error('avif_messages', 'avif_delete_success', "Удалено $count AVIF изображений.", 'success');
    }

    /**
     * Логирование.
     */
    private function log($message)
    {
        $timestamp = date('Y-m-d H:i:s');
        file_put_contents($this->log_file, "[$timestamp] $message\n", FILE_APPEND);
    }

    /**
     * Показать логи.
     */
    private function show_logs()
    {
        if (file_exists($this->log_file)) {
            $logs = file_get_contents($this->log_file);
            echo '<div style="margin: 10px 0;"><pre>' . esc_html($logs) . '</pre></div>';
        } else {
            echo '<div style="margin: 10px 0;">Лог-файл не найден.</div>';
        }
    }

    /**
     * Очистка логов.
     */
    private function clear_logs()
    {
        if (file_exists($this->log_file)) {
            file_put_contents($this->log_file, '');
            add_settings_error('avif_messages', 'avif_log_cleared', 'Логи успешно очищены.', 'success');
        }
    }

    /**
     * Получение пути к папке.
     */
    private function get_folder_path($folder)
    {
        $wp_upload_dir = wp_upload_dir();
        if ($folder === 'uploads') {
            return $wp_upload_dir['basedir'];
        } elseif ($folder === 'themes') {
            return get_template_directory();
        }
        return false;
    }

    /**
     * Рекурсивное получение изображений в директории.
     */
    private function get_images_in_directory_recursive($path)
    {
        $images = array();
        $allowed_extensions = array('jpg', 'jpeg', 'png');

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $file_path = $file->getPathname();
                $file_info = pathinfo($file_path);
                if (isset($file_info['extension']) && in_array(strtolower($file_info['extension']), $allowed_extensions)) {
                    $images[] = $file_path;
                }
            }
        }
        return $images;
    }
}

// Инициализация плагина.
new AVIF_Image_Converter();

// Отображение сообщений.
add_action('admin_notices', function () {
    settings_errors('avif_messages');
});
