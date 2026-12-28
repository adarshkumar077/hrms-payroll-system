/// Build-time configuration. Override with
/// `--dart-define=API_BASE_URL=https://hrms.example.com/api/v1`.
class AppConfig {
  const AppConfig._();

  static const String apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://localhost:3001/api/v1',
  );

  static const String appName = 'EITF HRMS';
}
