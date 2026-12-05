#define WIN32_LEAN_AND_MEAN
#define NOMINMAX
#include <windows.h>
#include <array>

namespace {
constexpr wchar_t owner_class[] = L"OmnigoTrayMenuOwner";
constexpr COLORREF navy = RGB(19, 26, 39);
constexpr COLORREF selected = RGB(43, 54, 71);
constexpr COLORREF gold = RGB(215, 184, 115);
constexpr COLORREF text = RGB(237, 241, 247);
constexpr COLORREF muted = RGB(217, 180, 165);

struct Entry {
    const wchar_t* label;
    bool heading = false;
    bool quit = false;
};

struct Appearance {
    int dpi;
    HFONT font;
    HBRUSH background;
    HBRUSH highlight;
    HBRUSH accent;
    int width;
};

int scale(int value, int dpi) { return MulDiv(value, dpi, 96); }

LRESULT CALLBACK owner_proc(HWND hwnd, UINT message, WPARAM wparam, LPARAM lparam) {
    const auto* appearance = reinterpret_cast<const Appearance*>(GetWindowLongPtrW(hwnd, GWLP_USERDATA));
    if (appearance && message == WM_MEASUREITEM) {
        auto& item = *reinterpret_cast<MEASUREITEMSTRUCT*>(lparam);
        const auto* entry = reinterpret_cast<const Entry*>(item.itemData);
        if (item.CtlType == ODT_MENU && entry) {
            item.itemWidth = appearance->width;
            item.itemHeight = scale(entry->heading ? 27 : 34, appearance->dpi);
            return TRUE;
        }
    }
    if (appearance && message == WM_DRAWITEM) {
        const auto& item = *reinterpret_cast<const DRAWITEMSTRUCT*>(lparam);
        const auto* entry = reinterpret_cast<const Entry*>(item.itemData);
        if (item.CtlType == ODT_MENU && entry) {
            const int saved = SaveDC(item.hDC);
            if (!saved) return FALSE;
            const auto px = [appearance](int value) { return scale(value, appearance->dpi); };
            const RECT area = item.rcItem;
            const bool active = !entry->heading && (item.itemState & ODS_SELECTED);
            FillRect(item.hDC, &area, active ? appearance->highlight : appearance->background);
            if (active || entry->heading) {
                RECT line = area;
                if (active) line.right = line.left + px(2);
                else {
                    line.top = line.bottom - px(1);
                    line.left += px(10);
                    line.right -= px(10);
                }
                FillRect(item.hDC, &line, appearance->accent);
            }

            SelectObject(item.hDC, appearance->font);
            SetBkMode(item.hDC, TRANSPARENT);
            SetTextColor(item.hDC, active || entry->heading ? gold : entry->quit ? muted : text);
            RECT label = area;
            label.left += px(entry->heading ? 12 : 28);
            label.right -= px(15);
            DrawTextW(item.hDC, entry->label, -1, &label, DT_SINGLELINE | DT_VCENTER | DT_NOPREFIX);
            if (item.itemState & ODS_CHECKED) {
                const int center = (area.top + area.bottom) / 2;
                const int x = area.left + px(10);
                const HPEN pen = CreatePen(PS_SOLID, px(2), gold);
                if (pen) {
                    const auto previous = SelectObject(item.hDC, pen);
                    MoveToEx(item.hDC, x, center, nullptr);
                    LineTo(item.hDC, x + px(3), center + px(3));
                    LineTo(item.hDC, x + px(9), center - px(3));
                    SelectObject(item.hDC, previous);
                    DeleteObject(pen);
                }
            }
            RestoreDC(item.hDC, saved);
            return TRUE;
        }
    }
    return DefWindowProcW(hwnd, message, wparam, lparam);
}

bool append(HMENU menu, const Entry& entry, UINT id, bool themed,
            bool checked = false, HMENU submenu = nullptr) {
    MENUITEMINFOW item{};
    item.cbSize = sizeof(item);
    item.fMask = MIIM_ID | MIIM_STATE | MIIM_FTYPE | MIIM_STRING;
    item.wID = id;
    item.fType = themed ? MFT_OWNERDRAW : MFT_STRING;
    item.fState = entry.heading ? MFS_DISABLED : MFS_ENABLED;
    if (checked) item.fState |= MFS_CHECKED;
    item.dwTypeData = const_cast<wchar_t*>(entry.label);
    if (themed) {
        item.fMask |= MIIM_DATA;
        item.dwItemData = reinterpret_cast<ULONG_PTR>(&entry);
    }
    if (submenu) {
        item.fMask |= MIIM_SUBMENU;
        item.hSubMenu = submenu;
    }
    return InsertMenuItemW(menu, GetMenuItemCount(menu), TRUE, &item) != FALSE;
}

bool high_contrast() {
    HIGHCONTRASTW settings{};
    settings.cbSize = sizeof(settings);
    return SystemParametersInfoW(SPI_GETHIGHCONTRAST, sizeof(settings), &settings, 0)
        && (settings.dwFlags & HCF_HIGHCONTRASTON);
}
}

extern "C" int omnigo_show_tray_popup(LONG x, LONG y, const wchar_t* const* labels,
                                       UINT window_mode, BOOL startup) {
    // TrackPopupMenu runs a nested message loop on the tray's UI thread.
    static thread_local bool open = false;
    if (open) return 0;
    const HINSTANCE instance = GetModuleHandleW(nullptr);
    WNDCLASSW window_class{};
    window_class.hInstance = instance;
    window_class.lpszClassName = owner_class;
    window_class.lpfnWndProc = owner_proc;
    if (!RegisterClassW(&window_class) && GetLastError() != ERROR_CLASS_ALREADY_EXISTS) return -1;

    // Position the owner on the tray's monitor so Windows chooses the correct DPI.
    HWND owner = CreateWindowExW(WS_EX_TOOLWINDOW, owner_class, L"", WS_POPUP,
                                 x, y, 1, 1, nullptr, nullptr, instance, nullptr);
    if (!owner) return -1;
    open = true;
    const UINT dpi = GetDpiForWindow(owner);
    Appearance appearance{static_cast<int>(dpi ? dpi : 96)};
    const std::array<Entry, 9> entries = {{
        {labels[0]}, {labels[1]}, {labels[2]}, {labels[3]}, {labels[4]},
        {labels[5]}, {labels[6]}, {labels[7]}, {labels[8], false, true}
    }};
    const Entry heading{L"OMNIGO GLOBAL", true};
    bool themed = !high_contrast();
    if (themed) {
        appearance.font = CreateFontW(-scale(14, appearance.dpi), 0, 0, 0, FW_MEDIUM,
                                      FALSE, FALSE, FALSE, DEFAULT_CHARSET, OUT_DEFAULT_PRECIS,
                                      CLIP_DEFAULT_PRECIS, CLEARTYPE_QUALITY, DEFAULT_PITCH, L"Segoe UI");
        appearance.background = CreateSolidBrush(navy);
        appearance.highlight = CreateSolidBrush(selected);
        appearance.accent = CreateSolidBrush(gold);
        HDC dc = GetDC(owner);
        themed = dc && appearance.font && appearance.background && appearance.highlight && appearance.accent;
        if (themed) {
            const auto previous = SelectObject(dc, appearance.font);
            for (const auto& entry : entries) {
                SIZE size{};
                GetTextExtentPoint32W(dc, entry.label, lstrlenW(entry.label), &size);
                if (size.cx > appearance.width) appearance.width = size.cx;
            }
            SelectObject(dc, previous);
            appearance.width += scale(52, appearance.dpi);
            SetWindowLongPtrW(owner, GWLP_USERDATA, reinterpret_cast<LONG_PTR>(&appearance));
        }
        if (dc) ReleaseDC(owner, dc);
    }

    HMENU menu = CreatePopupMenu();
    HMENU settings = CreatePopupMenu();
    bool complete = menu && settings;
    if (complete && themed) {
        MENUINFO info{};
        info.cbSize = sizeof(info);
        info.fMask = MIM_BACKGROUND;
        info.hbrBack = appearance.background;
        SetMenuInfo(menu, &info);
        SetMenuInfo(settings, &info);
        complete = append(menu, heading, 0, true);
    }
    for (UINT i = 4; complete && i <= 7; ++i) {
        complete = append(settings, entries[i], i + 1, themed, i == 7 ? startup != FALSE : window_mode == i);
    }
    for (UINT i = 0; complete && i < 3; ++i) complete = append(menu, entries[i], i + 1, themed);
    const bool attached = complete && append(menu, entries[3], 4, themed, false, settings);
    complete = attached && append(menu, entries[8], 9, themed);
    int action = -1;
    if (complete) {
        ShowWindow(owner, SW_SHOWNOACTIVATE);
        SetForegroundWindow(owner);
        action = static_cast<int>(TrackPopupMenuEx(menu, TPM_RETURNCMD | TPM_RIGHTBUTTON |
                    TPM_RIGHTALIGN | TPM_BOTTOMALIGN | TPM_WORKAREA, x, y, owner, nullptr));
        PostMessageW(owner, WM_NULL, 0, 0);
    }
    if (menu) DestroyMenu(menu);
    if (!attached && settings) DestroyMenu(settings);
    DestroyWindow(owner);
    if (appearance.font) DeleteObject(appearance.font);
    if (appearance.background) DeleteObject(appearance.background);
    if (appearance.highlight) DeleteObject(appearance.highlight);
    if (appearance.accent) DeleteObject(appearance.accent);
    open = false;
    return action;
}
