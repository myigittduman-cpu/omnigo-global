use super::*;
use std::{process::Command, time::Instant};
use tauri::{RunEvent, WebviewUrl};
use windows::Win32::Graphics::Dwm::{DwmGetWindowAttribute, DWMWA_CLOAKED};
use windows::Win32::UI::WindowsAndMessaging::{IsIconic, IsWindowVisible, IsZoomed};

fn uncloaked(window: &tauri::WebviewWindow) -> bool {
    let mut state = 0u32;
    unsafe {
        DwmGetWindowAttribute(window.hwnd().unwrap(), DWMWA_CLOAKED, (&mut state as *mut u32).cast(), 4).is_ok()
            && state == 0
    }
}

fn wait_for(mut condition: impl FnMut() -> bool) -> bool {
    let deadline = Instant::now() + Duration::from_secs(12);
    while Instant::now() < deadline {
        if condition() { return true; }
        std::thread::sleep(Duration::from_millis(30));
    }
    false
}

#[test]
#[ignore = "Windows masaüstünde WebView2 ile çalıştırılır"]
fn existing_background_window_reopens() {
    let first_action = std::env::var("OMNIGO_TEST_TRAY_MODE").ok();
    let secondary = std::env::var("OMNIGO_ACTIVATION_TEST_ID").ok();
    let namespace = secondary.clone().unwrap_or_else(|| format!("com.omnigoglobal.activation-test-{}", std::process::id()));
    let data = tempfile::tempdir().unwrap();
    let data_path = data.path().to_path_buf();
    let mut context = tauri::generate_context!();
    context.config_mut().identifier = namespace.clone();
    let is_secondary = secondary.is_some();
    let app = tauri::Builder::default().any_thread()
        .plugin(tauri_plugin_single_instance::init(|app, _, _| crate::background::open(app)))
        .setup(move |app| {
            if is_secondary { return Err(std::io::Error::other("İkinci pencere oluşturuldu.").into()); }
            crate::background::begin_test_silent_start();
            crate::application_preferences::initialize(app.handle());
            let window = WebviewWindowBuilder::new(app, "main", WebviewUrl::App("welcome.html".into()))
                .title("Omnigo pencere doğrulaması")
                .visible(false).inner_size(420.0, 320.0).data_directory(data_path).build()?;
            crate::window_presentation::prepare_hidden(&window, crate::window_presentation::WindowMode::Maximized, true)?;
            WINDOW_PREPARED.store(true, Ordering::Release);
            Ok(())
        })
        .build(context).unwrap();
    let outcome = app.run_return(move |app, event| {
        if !matches!(event, RunEvent::Ready) { return; }
        let handle = app.clone();
        let namespace = namespace.clone();
        let first_action = first_action.clone();
        std::thread::spawn(move || {
            let run = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
                let window = handle.get_webview_window("main").unwrap();
                let original = window.hwnd().unwrap();
                let visible = || unsafe { IsWindowVisible(original).as_bool() && !IsIconic(original).as_bool() }
                    && window.is_visible().unwrap() && !window.is_minimized().unwrap()
                    && uncloaked(&window) && !pending() && !crate::background::silent();
                let maximized = || visible() && window.is_maximized().unwrap() && unsafe { IsZoomed(original).as_bool() };
                assert!(wait_for(|| !window.is_visible().unwrap() && !uncloaked(&window)
                    && !unsafe { IsWindowVisible(original).as_bool() }));
                let shortcut = || {
                    let status = Command::new(std::env::current_exe().unwrap())
                        .args(["--exact", "startup::activation_test::existing_background_window_reopens", "--ignored"])
                        .env("OMNIGO_ACTIVATION_TEST_ID", &namespace)
                        .status().unwrap();
                    assert!(status.success(), "Kısayol isteği mevcut sürece ulaşmadı.");
                };
                let select_mode = |mode: &'static str| {
                    let app = handle.clone();
                    handle.run_on_main_thread(move || crate::tray_menu::dispatch(&app, mode)).unwrap();
                };
                match first_action.as_deref() {
                    Some("fullscreen") => {
                        select_mode("fullscreen");
                        assert!(wait_for(|| visible() && window.is_fullscreen().unwrap()));
                        select_mode("maximized");
                    }
                    _ => shortcut(),
                }
                assert!(wait_for(|| maximized() && !window.is_fullscreen().unwrap()));
                window.minimize().unwrap();
                assert!(wait_for(|| window.is_minimized().unwrap()));
                shortcut();
                assert!(wait_for(maximized));
                select_mode("windowed");
                assert!(wait_for(|| visible() && !window.is_maximized().unwrap()));
                let size = window.inner_size().unwrap();
                window.hide().unwrap();
                assert!(wait_for(|| !window.is_visible().unwrap()));
                crate::background::open(&handle);
                assert!(wait_for(visible));
                assert_eq!(window.inner_size().unwrap(), size);
                assert_eq!(handle.get_webview_window("main").unwrap().hwnd().unwrap(), original);
                let dir = handle.path().app_local_data_dir().unwrap();
                assert_eq!(dir.file_name().unwrap(), namespace.as_str());
                std::fs::remove_file(dir.join("application-settings.json")).unwrap();
                let _ = std::fs::remove_dir(dir);
            }));
            handle.exit(if run.is_ok() { 0 } else { 1 });
        });
    });
    assert_eq!(outcome, 0);
}
