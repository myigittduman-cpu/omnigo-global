use std::{
    sync::{atomic::{AtomicU64, Ordering}, Mutex},
    time::{Duration, Instant},
};
use tauri::{AppHandle, Manager, WebviewWindow};

static WEB_UPDATE_RELOAD: Mutex<Option<Instant>> = Mutex::new(None);
static CAPTION_GENERATION: AtomicU64 = AtomicU64::new(0);


#[tauri::command]
pub async fn desktop_action(app: AppHandle, window: WebviewWindow, action: String, viewport: Option<crate::startup_gate::Viewport>) -> Result<bool, String> {
    let url = window.url().map_err(|_| "Pencere doğrulanamadı.")?;
    if window.label() != "main" || !crate::reports::allowed_origin(&url, &app.config().identifier) {
        return Err("Bu sayfadan uygulama denetimlerine erişilemiyor.".into());
    }
    match action.as_str() {
        "open_website" => { crate::website::open()?; },
        value if value.starts_with("workspace_login:") => {
            crate::website::open_workspace_login(&value["workspace_login:".len()..])?;
        },
        value if value.starts_with("storefront_preview:") => {
            if app.config().identifier != "com.omnigoglobal.admin" { return Err("Site önizlemesi yalnız yönetici uygulamasında açılabilir.".into()); }
            let company = value.strip_prefix("storefront_preview:").and_then(|v| v.parse::<u32>().ok())
                .ok_or("Mağaza seçimi geçersiz.")?;
            crate::website::open_storefront(company)?;
        },
        value if value.starts_with("website_management:") => {
            let (company, site) = value.trim_start_matches("website_management:").split_once(':').ok_or("Site bağlantısı geçersiz.")?;
            let company = company.parse::<u32>().map_err(|_| "Mağaza seçimi geçersiz.")?;
            crate::website::open_management(url.host_str().ok_or("Portal adresi geçersiz.")?, company, site)?;
        },
        "check_updates" => {
            tauri::async_runtime::spawn_blocking(move || crate::updates::run_check(&app, true))
                .await.map_err(|_| "Güncelleme kontrolü tamamlanamadı.")?;
        },
        "toolbar_ready" => {
            // Avoid changing the native frame when its custom caption is already active.
            if window.is_decorated().map_err(window_error)? {
                window.set_decorations(false).map_err(window_error)?;
                crate::application_icon::apply(&window).map_err(window_error)?;
            }
            if let Ok(mut requested) = WEB_UPDATE_RELOAD.lock() { requested.take(); }
            CAPTION_GENERATION.fetch_add(1, Ordering::AcqRel);
            return crate::startup::reveal_ready(app).await;
        },
        "reload_web_update" => {
            *WEB_UPDATE_RELOAD.lock().map_err(|_| "Güncelleme penceresi hazırlanamadı.")? = Some(Instant::now());
            if let Err(error) = window.reload() {
                if let Ok(mut requested) = WEB_UPDATE_RELOAD.lock() { requested.take(); }
                return Err(window_error(error));
            }
            return Ok(true);
        },
        "content_ready" => { return crate::startup::content_ready(app,viewport).await; },
        "language:tr" | "language:en" | "language:de" => { crate::native_language::set(&app, &action[9..])?; },
        "window_state" => {},
        "take_notification_settings" => { return Ok(crate::tray_menu::take_notification_settings()); },
        "minimize" => window.minimize().map_err(window_error)?,
        "toggle_maximize" => {
            if window.is_maximized().map_err(window_error)? {
                window.unmaximize().map_err(window_error)?;
            } else {
                window.maximize().map_err(window_error)?;
            }
        },
        "start_dragging" => window.start_dragging().map_err(window_error)?,
        "close" => {
            window.close().map_err(window_error)?;
            return Ok(false);
        },
        _ => return Err("Uygulama işlemi desteklenmiyor.".into()),
    }
    window.is_maximized().map_err(window_error)
}

fn window_error(_: tauri::Error) -> String { "Pencere işlemi tamamlanamadı.".into() }

pub fn navigation_started(window: &WebviewWindow, destination: &tauri::Url) {
    let generation = CAPTION_GENERATION.fetch_add(1, Ordering::AcqRel) + 1;
    let app = window.app_handle().clone();
    let allowed = crate::reports::allowed_origin(destination, &app.config().identifier);
    let preserve_caption = WEB_UPDATE_RELOAD.lock().is_ok_and(|mut requested| {
        let preserve = allowed && requested.is_some_and(|at| at.elapsed() <= Duration::from_secs(3));
        if !preserve { requested.take(); }
        preserve
    });
    if !preserve_caption {
        restore_caption(window);
        return;
    }
    // An update reload keeps the current frame. Failed page loads regain system controls.
    std::thread::spawn(move || {
        std::thread::sleep(Duration::from_secs(8));
        let handle = app.clone();
        let _ = app.run_on_main_thread(move || {
            if CAPTION_GENERATION.load(Ordering::Acquire) == generation {
                if let Some(main) = handle.get_webview_window("main") { restore_caption(&main); }
            }
        });
    });
}

fn restore_caption(window: &WebviewWindow) {
    // Ordinary navigation and network errors retain usable system controls.
    if window.is_fullscreen().ok()!=Some(true){let _ = window.set_decorations(true);}
    let _ = crate::application_icon::apply(window);
}

#[cfg(windows)]
pub fn style_caption(window: &WebviewWindow) -> tauri::Result<()> {
    use windows::Win32::Graphics::Dwm::{DwmSetWindowAttribute, DWMWA_CAPTION_COLOR, DWMWA_TEXT_COLOR, DWMWA_BORDER_COLOR};
    let hwnd = window.hwnd()?;
    // Match the temporary fallback caption to the application while its page loads.
    for (attribute, color) in [(DWMWA_CAPTION_COLOR, 0x00211710u32),
        (DWMWA_TEXT_COLOR, 0x00F0EBE5u32), (DWMWA_BORDER_COLOR, 0x003E3329u32)] {
        unsafe { let _ = DwmSetWindowAttribute(hwnd, attribute, &color as *const u32 as _, std::mem::size_of::<u32>() as u32); }
    }
    Ok(())
}
