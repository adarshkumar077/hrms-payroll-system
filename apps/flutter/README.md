# EITF HRMS (Flutter)

One Flutter codebase for the web portal, Android and iOS. It replaces `apps/web` (Next.js) and `apps/mobile` (Expo). Backend contract: `docs/api-contract-core.md` (base path `/api/v1`).

## Run

```bash
flutter pub get
flutter run -d chrome --dart-define=API_BASE_URL=http://localhost:3001/api/v1   # default URL
flutter analyze && flutter test
flutter build web --release --dart-define=API_BASE_URL=https://hrms.example.com/api/v1
```

`API_BASE_URL` defaults to `http://localhost:3001/api/v1`. For a browser build the API must allow the page origin in CORS (the Node API allows `http://localhost:3000` only), or serve the web build and the API from one origin.

## Layout

```
lib/
  main.dart                      ProviderScope + MaterialApp.router
  core/
    api/        api_client.dart (Dio, interceptors, ApiClient facade), api_error.dart,
                session.dart (Session/SessionUser/Roles), token_store.dart
    config/     app_config.dart (API_BASE_URL)
    theme/      app_theme.dart (brand tokens from apps/web tailwind config)
    router/     app_routes.dart (THE module registry), app_router.dart, router_guards.dart
    widgets/    placeholder_page.dart
  features/<feature>/{data,presentation}
    auth/       login (password, mobile OTP, first-run setup, 2FA code), forced password change
    shell/      responsive scaffold (sidebar >= 900px, drawer + bottom bar on phones)
    dashboard, employees, attendance, leave, holidays, shifts, payroll,
    reports, payslips, profile, settings   (placeholders)
```

## Auth transport

- Web: requests use `withCredentials`; login/OTP/setup/refresh send `X-Client: web`; refresh/logout also send `X-CSRF: 1`. The refresh token is the httpOnly `eitf_rt` cookie, never visible to Dart.
- Mobile: the refresh token comes back in the JSON body and is kept in `flutter_secure_storage`; the access token lives in memory only.
- A 401 triggers one single-flight refresh (parallel 401s share it, tokens rotate) and replays the request once. If the refresh is rejected the session is cleared and the router sends the user to `/login`.
- `403 PASSWORD_CHANGE_REQUIRED` flips the user to the forced password change screen.
- Errors are normalised to `ApiError(statusCode, message, code, requestId)`; validation arrays are joined with `, `.

## How to add a feature screen

1. **Data layer** in `lib/features/<feature>/data/`: a repository that takes `ApiClient` and returns typed models. Use `api.get/post/put/patch/delete`; they throw only `ApiError`. Money arrives as JSON numbers; date-only fields may be `YYYY-MM-DD` or a full ISO datetime, so parse with `DateTime.parse` and format with `intl`.
   ```dart
   final employeesRepoProvider =
       Provider((ref) => EmployeesRepository(ref.watch(apiClientProvider)));
   final employeesProvider = FutureProvider.autoDispose.family<Page, int>(
       (ref, page) => ref.watch(employeesRepoProvider).list(page: page));
   ```
2. **UI** in `lib/features/<feature>/presentation/`: a `ConsumerWidget` page. Replace the `PlaceholderPage` body of the existing `<feature>_page.dart` (it is already registered). Show errors with `errorMessage(e)`. The shell already provides the app bar/sidebar, so return the page body only (no `Scaffold`).
3. **Route**: edit the module's entry in `lib/core/router/app_routes.dart`. One `AppRoute` entry gives you the GoRouter route, the nav item, and the role guard. For a brand new module add an entry with `path`, `label`, `icon`, `group`, `roles` (`null` = everyone, otherwise a set of `Roles.*`), `requiresEmployee` for self-service pages, and `builder`. Detail pages go in `subRoutes` (paths relative to the module, e.g. `GoRoute(path: ':id', builder: ...)`) and inherit the role rule; guards match by path prefix so `/employees/abc` is protected by the `/employees` entry.
4. **Roles** should mirror `apps/web/src/lib/navigation.ts`. The server is the source of truth for permissions; the client rule only hides navigation and redirects.
5. **Tests**: unit-test repositories with the `FakeAdapter` in `test/api_client_test.dart` (inject it via `ApiClient.create(adapter: ...)`), and widget-test forms by overriding `apiClientProvider` (see `test/login_form_test.dart`).

Keep `flutter analyze` clean and `flutter test` green before committing.
