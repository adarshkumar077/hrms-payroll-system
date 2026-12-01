import 'package:dio/dio.dart';

/// Error thrown by every API call. Mirrors the backend error body
/// `{statusCode, message, code?, requestId?, timestamp?, path?}`.
class ApiError implements Exception {
  ApiError({
    required this.message,
    this.statusCode,
    this.code,
    this.requestId,
  });

  final String message;

  /// HTTP status, or null for network/timeout failures.
  final int? statusCode;

  /// Optional machine code, e.g. `PASSWORD_CHANGE_REQUIRED`,
  /// `CSRF_HEADER_REQUIRED`.
  final String? code;
  final String? requestId;

  bool get isNetwork => statusCode == null;
  bool get isUnauthorized => statusCode == 401;

  factory ApiError.fromDio(DioException e) {
    final existing = e.error;
    if (existing is ApiError) return existing;

    final res = e.response;
    final data = res?.data;
    if (res != null) {
      String? message;
      String? code;
      String? requestId;
      if (data is Map) {
        final m = data['message'];
        if (m is String) {
          message = m;
        } else if (m is List) {
          message = m.join(', ');
        }
        code = data['code'] as String?;
        requestId = data['requestId'] as String?;
      }
      return ApiError(
        statusCode: res.statusCode,
        message: (message == null || message.isEmpty)
            ? 'Request failed (${res.statusCode}).'
            : message,
        code: code,
        requestId: requestId,
      );
    }

    switch (e.type) {
      case DioExceptionType.connectionTimeout:
      case DioExceptionType.sendTimeout:
      case DioExceptionType.receiveTimeout:
        return ApiError(message: 'The server took too long to respond.');
      case DioExceptionType.cancel:
        return ApiError(message: 'Request cancelled.');
      default:
        return ApiError(
          message: 'Cannot reach the server. Check your connection.',
        );
    }
  }

  @override
  String toString() => 'ApiError($statusCode, $message)';
}

/// Turns any thrown object into a user-presentable message.
String errorMessage(Object error, [String fallback = 'Something went wrong.']) {
  if (error is ApiError) return error.message;
  return fallback;
}
