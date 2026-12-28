#include <windows.h>
#include <wchar.h>

static int failure(const wchar_t *message)
{
    MessageBoxW(NULL, message, L"Could not start the game", MB_OK | MB_ICONERROR);
    return 1;
}

int WINAPI wWinMain(HINSTANCE instance, HINSTANCE previous, PWSTR arguments, int show)
{
    (void)instance;
    (void)previous;
    (void)arguments;
    (void)show;

    wchar_t path[32768];
    DWORD length = GetModuleFileNameW(NULL, path, ARRAYSIZE(path));
    if (length == 0 || length >= ARRAYSIZE(path) - 32) {
        return failure(L"Could not locate the game executable.");
    }
    wchar_t *separator = wcsrchr(path, L'\\');
    if (separator == NULL) {
        return failure(L"Could not locate the game folder.");
    }
    wcscpy(separator + 1, L"bin\\runtime");
    if (!SetCurrentDirectoryW(path)) {
        return failure(L"The game's bin\\runtime folder is missing.");
    }
    wcscat(path, L"\\php.exe");
    SetEnvironmentVariableW(L"PHP_INI_SCAN_DIR", L"");
    wchar_t withConfig[] = L"php.exe -c php.ini -d ffi.enable=1 ..\\engine.phar";
    wchar_t withoutConfig[] = L"php.exe -n -d ffi.enable=1 ..\\engine.phar";
    wchar_t *command = GetFileAttributesW(L"php.ini") != INVALID_FILE_ATTRIBUTES ? withConfig : withoutConfig;

    wchar_t temporary[MAX_PATH];
    wchar_t logPath[MAX_PATH] = L"";
    SECURITY_ATTRIBUTES inherit = { sizeof(inherit), NULL, TRUE };
    STARTUPINFOW startup = { 0 };
    startup.cb = sizeof(startup);
    HANDLE log = INVALID_HANDLE_VALUE, input = INVALID_HANDLE_VALUE;
    DWORD temporaryLength = GetTempPathW(ARRAYSIZE(temporary), temporary);
    if (temporaryLength > 0 && temporaryLength < ARRAYSIZE(temporary) && GetTempFileNameW(temporary, L"pge", 0, logPath)) {
        log = CreateFileW(logPath, GENERIC_WRITE, FILE_SHARE_READ, &inherit, CREATE_ALWAYS, FILE_ATTRIBUTE_NORMAL, NULL);
        input = CreateFileW(L"NUL", GENERIC_READ, FILE_SHARE_READ, &inherit, OPEN_EXISTING, 0, NULL);
        if (log != INVALID_HANDLE_VALUE && input != INVALID_HANDLE_VALUE) {
            startup.dwFlags = STARTF_USESTDHANDLES;
            startup.hStdInput = input;
            startup.hStdOutput = startup.hStdError = log;
        }
    }

    PROCESS_INFORMATION process;
    BOOL started = CreateProcessW(path, command, NULL, NULL, startup.dwFlags != 0, CREATE_NO_WINDOW, NULL, NULL,
        &startup, &process);
    if (log != INVALID_HANDLE_VALUE) CloseHandle(log);
    if (input != INVALID_HANDLE_VALUE) CloseHandle(input);
    if (!started) {
        if (logPath[0] != L'\0') DeleteFileW(logPath);
        return failure(L"Check that bin\\runtime contains php.exe and its required DLLs.");
    }

    CloseHandle(process.hThread);
    DWORD status = 1;
    WaitForSingleObject(process.hProcess, INFINITE);
    GetExitCodeProcess(process.hProcess, &status);
    CloseHandle(process.hProcess);
    if (status == 0 || startup.dwFlags == 0) {
        if (logPath[0] != L'\0') DeleteFileW(logPath);
    }
    if (status == 0) return 0;
    if (startup.dwFlags == 0) return failure(L"Check the bundled PHP configuration and PHP-GLFW extension.");
    wchar_t message[MAX_PATH + 80];
    swprintf(message, ARRAYSIZE(message), L"The game exited with code %lu. See the log at\n%ls", status, logPath);
    return failure(message);
}
