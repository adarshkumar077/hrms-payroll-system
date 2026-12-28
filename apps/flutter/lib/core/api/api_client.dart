import 'dart:async';
import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

import '../config/app_config.dart';
import 'api_error.dart';
import 'session.dart';
import 'token_store.dart';

/// Request `extra` flags.
const kExtraNoAuth = 'noAuth'; // public endpoint: no bearer, no refresh retry
const kExtraRetried = 'retried'; // already retried once after a refresh

const _webClientPaths = {
  '/auth/login',
  '/auth/otp/verify',
  '/auth/setup/super-admin',
  '/auth/refresh',
};
const _csrfPaths = {'/auth/refresh', '/auth/logout'};

/// Headers the web transport needs (contract section 1.4). Mobile sends none.
Map<String, String> transportHeaders(String path, {required bool isWeb}) {
  if (!isWeb) return const {};
  return {
    if (_webClientPaths.contains(path)) 'X-Client': 'web',
    if (_csrfPaths.contains(path)) 'X-CSRF': '1',
  };
}

Dio createDio({
  String? baseUrl,
  HttpClientAdapter? adapter,
  Duration timeout = const Duration(seconds: 20),
}) {
  final dio = Dio(
    BaseOptions(
      baseUrl: baseUrl ?? AppConfig.apiBaseUrl,
      connectTimeout: timeout,
      receiveTimeout: timeout,
      sendTimeout: kIsWeb ? null : timeout,
      contentType: Headers.jsonContentType,
      // Web: send/receive the httpOnly eitf_rt cookie cross-origin.
      extra: {'withCredentials': true},
    ),
  );
  if (adapter != null) dio.httpClientAdapter = adapter;
  return dio;
}

/// Rotates the refresh token. Concurrent callers share one in-flight request
/// (single-flight): refresh tokens rotate, so two parallel refreshes would
/// revoke each other.
class SessionRefresher {
  SessionRefresher({
    required Dio rawDio,
    required TokenStore tokens,
    bool? isWeb,
    this.onRefreshed,
    this.onExpired,
  })  : _dio = rawDio,
        // ignore: prefer_initializing_formals
        _tokens = tokens,
        _isWeb = isWeb ?? kIsWeb;

  final Dio _dio;
  final TokenStore _tokens;
  final bool _isWeb;

  /// Called after a successful refresh (also used for session restore).
  void Function(Session session)? onRefreshed;

  /// Called when the server rejects the refresh token (session is gone).
  void Function()? onExpired;

  Future<bool>? _inFlight;

  /// Returns true when a new access token is available.
  Future<bool> refresh() {
    return _inFlight ??= _doRefresh().whenComplete(() => _inFlight = null);
  }

  Future<bool> _doRefresh() async {
    final stored = _isWeb ? null : await _tokens.readRefreshToken();
    if (!_isWeb && stored == null) {
      return false; // nothing to refresh with: not an expiry, just no session
    }
    try {
      final res = await _dio.post<Map<String, dynamic>>(
        '/auth/refresh',
        data: stored == null ? <String, dynamic>{} : {'refreshToken': stored},
        options: Options(
          headers: transportHeaders('/auth/refresh', isWeb: _isWeb),
          extra: {kExtraNoAuth: true},
        ),
      );
      final session = Session.fromJson(res.data!);
      _tokens.accessToken = session.accessToken;
      if (!_isWeb && session.refreshToken != null) {
        await _tokens.writeRefreshToken(session.refreshToken);
      }
      onRefreshed?.call(session);
      return true;
    } on DioException catch (e) {
      final status = e.response?.statusCode;
      if (status == 401 || status == 403) {
        await _tokens.clear();
        onExpired?.call();
      }
      return false;
    }
  }
}

/// Adds the bearer token, and on 401 runs one refresh then replays the
/// request once.
class AuthInterceptor extends InterceptorsWrapper {
  AuthInterceptor({
    required this.dio,
    required this.tokens,
    required this.refresher,
    this.onPasswordChangeRequired,
  });

  final Dio dio;
  final TokenStore tokens;
  final SessionRefresher refresher;
  final void Function()? onPasswordChangeRequired;

  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    final token = tokens.accessToken;
    if (options.extra[kExtraNoAuth] != true && token != null) {
      options.headers['Authorization'] = 'Bearer $token';
    }
    options.headers.addAll(transportHeaders(options.path,
        isWeb: kIsWeb));
    handler.next(options);
  }

  @override
  Future<void> onError(
      DioException err, ErrorInterceptorHandler handler) async {
    final req = err.requestOptions;
    final status = err.response?.statusCode;

    final data = err.response?.data;
    if (status == 403 &&
        data is Map &&
        data['code'] == 'PASSWORD_CHANGE_REQUIRED') {
      onPasswordChangeRequired?.call();
    }

    final canRetry = status == 401 &&
        req.extra[kExtraNoAuth] != true &&
        req.extra[kExtraRetried] != true;
    if (!canRetry) return handler.next(err);

    // The interceptor queue is serial, but the token may already have been
    // rotated by an earlier queued request: skip the extra refresh then.
    final sent = req.headers['Authorization'];
    final current = tokens.accessToken;
    final alreadyRotated = current != null && sent != 'Bearer $current';
    final ok = alreadyRotated || await refresher.refresh();
    if (!ok) return handler.next(err);

    try {
      final retry = req.copyWith(
        headers: {...req.headers, 'Authorization': 'Bearer ${tokens.accessToken}'},
        extra: {...req.extra, kExtraRetried: true},
      );
      handler.resolve(await dio.fetch<dynamic>(retry));
    } on DioException catch (e) {
      handler.next(e);
    }
  }
}

/// Maps every failure to an [ApiError] (in `DioException.error`).
class ErrorMappingInterceptor extends Interceptor {
  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    handler.next(err.copyWith(error: ApiError.fromDio(err)));
  }
}

/// Binary/text file returned by [ApiClient.download].
class DownloadedFile {
  const DownloadedFile({
    required this.bytes,
    required this.filename,
    this.contentType,
    this.headers = const {},
  });
  final Uint8List bytes;
  final String filename;
  final String? contentType;

  /// Lower-cased response headers (first value), e.g. `x-missing-uan`.
  final Map<String, String> headers;
}

/// Thin facade features use. All methods throw [ApiError] only.
class ApiClient {
  ApiClient({
    required this.dio,
    required this.tokens,
    required this.refresher,
    VoidCallback? onPasswordChangeRequired,
  }) {
    dio.interceptors.addAll([
      ErrorMappingInterceptor(),
      AuthInterceptor(
        dio: dio,
        tokens: tokens,
        refresher: refresher,
        onPasswordChangeRequired: onPasswordChangeRequired,
      ),
    ]);
  }

  /// Convenience constructor that wires a Dio, refresher and interceptors.
  factory ApiClient.create({
    required TokenStore tokens,
    String? baseUrl,
    HttpClientAdapter? adapter,
    VoidCallback? onPasswordChangeRequired,
    bool? isWeb,
  }) {
    final dio = createDio(baseUrl: baseUrl, adapter: adapter);
    // Separate Dio without interceptors: the refresh call must not loop.
    final raw = createDio(baseUrl: baseUrl, adapter: adapter);
    raw.interceptors.add(ErrorMappingInterceptor());
    final refresher = SessionRefresher(
      rawDio: raw,
      tokens: tokens,
      isWeb: isWeb,
    );
    return ApiClient(
      dio: dio,
      tokens: tokens,
      refresher: refresher,
      onPasswordChangeRequired: onPasswordChangeRequired,
    );
  }

  final Dio dio;
  final TokenStore tokens;
  final SessionRefresher refresher;

  /// [auth] false marks a public endpoint (login, OTP, setup).
  Future<T> get<T>(String path,
          {Map<String, dynamic>? query, bool auth = true}) =>
      _send<T>('GET', path, query: query, auth: auth);

  Future<T> post<T>(String path, {Object? body, bool auth = true}) =>
      _send<T>('POST', path, body: body, auth: auth);

  Future<T> put<T>(String path, {Object? body}) =>
      _send<T>('PUT', path, body: body);

  Future<T> patch<T>(String path, {Object? body}) =>
      _send<T>('PATCH', path, body: body);

  Future<T> delete<T>(String path) => _send<T>('DELETE', path);

  Future<T> _send<T>(
    String method,
    String path, {
    Object? body,
    Map<String, dynamic>? query,
    bool auth = true,
  }) async {
    try {
      final res = await dio.request<dynamic>(
        path,
        data: body,
        queryParameters: query,
        options: Options(
          method: method,
          extra: {if (!auth) kExtraNoAuth: true},
        ),
      );
      return res.data as T;
    } on DioException catch (e) {
      throw ApiError.fromDio(e);
    }
  }

  /// GET a file (xlsx, csv, txt, html). Throws [ApiError] only; error bodies
  /// (JSON) are decoded so the server message is preserved.
  Future<DownloadedFile> download(String path,
      {Map<String, dynamic>? query, String fallbackName = 'download'}) async {
    try {
      final res = await dio.get<List<int>>(
        path,
        queryParameters: query,
        options: Options(responseType: ResponseType.bytes),
      );
      final headers = <String, String>{
        for (final e in res.headers.map.entries)
          if (e.value.isNotEmpty) e.key.toLowerCase(): e.value.first,
      };
      final cd = headers['content-disposition'] ?? '';
      final m = RegExp('filename="?([^";]+)"?').firstMatch(cd);
      return DownloadedFile(
        bytes: Uint8List.fromList(res.data ?? const []),
        filename: m?.group(1) ?? fallbackName,
        contentType: headers['content-type'],
        headers: headers,
      );
    } on DioException catch (e) {
      final data = e.response?.data;
      if (data is List<int> && e.response?.statusCode != null) {
        try {
          final j = jsonDecode(utf8.decode(data));
          final fake = DioException(
              requestOptions: e.requestOptions,
              type: e.type,
              response: Response(
                  requestOptions: e.requestOptions,
                  statusCode: e.response!.statusCode,
                  data: j));
          throw ApiError.fromDio(fake);
        } on FormatException {
          // fall through
        }
      }
      throw ApiError.fromDio(e);
    }
  }
}
