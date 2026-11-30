import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:eitf_hrms/core/api/api_client.dart';
import 'package:eitf_hrms/core/api/api_error.dart';
import 'package:eitf_hrms/core/api/token_store.dart';
import 'package:flutter_test/flutter_test.dart';

typedef Handler = Future<(int, Object?)> Function(RequestOptions o);

class FakeAdapter implements HttpClientAdapter {
  FakeAdapter(this.handler);

  final Handler handler;
  final List<RequestOptions> requests = [];

  @override
  Future<ResponseBody> fetch(RequestOptions options,
      Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    requests.add(options);
    final (status, body) = await handler(options);
    return ResponseBody.fromString(
      jsonEncode(body),
      status,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

Map<String, dynamic> sessionJson(String access, {String? refresh}) => {
      'accessToken': access,
      'refreshToken': ?refresh,
      'forcePasswordChange': false,
      'user': {
        'id': 'u1',
        'companyId': 'c1',
        'displayName': 'Test',
        'roles': ['EMPLOYEE'],
        'employeeId': 'e1',
      },
    };

void main() {
  group('ApiClient refresh', () {
    test('adds bearer header and returns data', () async {
      final tokens = MemoryTokenStore()..accessToken = 'A1';
      final adapter = FakeAdapter((o) async => (200, {'ok': true}));
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: false);
      final res = await api.get<Map<String, dynamic>>('/thing');
      expect(res['ok'], true);
      expect(adapter.requests.single.headers['Authorization'], 'Bearer A1');
    });

    test('401 triggers one refresh then retries with the new token', () async {
      final tokens = MemoryTokenStore(refreshToken: 'R1')..accessToken = 'old';
      final adapter = FakeAdapter((o) async {
        if (o.path == '/auth/refresh') {
          expect(o.data, {'refreshToken': 'R1'});
          return (200, sessionJson('new', refresh: 'R2'));
        }
        return o.headers['Authorization'] == 'Bearer new'
            ? (200, {'data': 1})
            : (401, {'statusCode': 401, 'message': 'Unauthorized'});
      });
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: false);

      final res = await api.get<Map<String, dynamic>>('/employees');

      expect(res['data'], 1);
      expect(tokens.accessToken, 'new');
      expect(await tokens.readRefreshToken(), 'R2'); // rotated token stored
      expect(adapter.requests.where((r) => r.path == '/auth/refresh').length, 1);
      expect(adapter.requests.where((r) => r.path == '/employees').length, 2);
    });

    test('parallel 401s share a single refresh (single-flight)', () async {
      final tokens = MemoryTokenStore(refreshToken: 'R1')..accessToken = 'old';
      final gate = Completer<void>();
      final adapter = FakeAdapter((o) async {
        if (o.path == '/auth/refresh') {
          await gate.future;
          return (200, sessionJson('new', refresh: 'R2'));
        }
        return o.headers['Authorization'] == 'Bearer new'
            ? (200, {'path': o.path})
            : (401, {'statusCode': 401, 'message': 'Unauthorized'});
      });
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: false);

      final futures = [
        api.get<Map<String, dynamic>>('/a'),
        api.get<Map<String, dynamic>>('/b'),
        api.get<Map<String, dynamic>>('/c'),
      ];
      await Future<void>.delayed(const Duration(milliseconds: 50));
      gate.complete();
      final results = await Future.wait(futures);

      expect(results.map((r) => r['path']), ['/a', '/b', '/c']);
      expect(adapter.requests.where((r) => r.path == '/auth/refresh').length, 1);
    });

    test('failed refresh clears the session and surfaces the 401', () async {
      final tokens = MemoryTokenStore(refreshToken: 'R1')..accessToken = 'old';
      final adapter = FakeAdapter((o) async => o.path == '/auth/refresh'
          ? (401, {'statusCode': 401, 'message': 'Invalid refresh token'})
          : (401, {'statusCode': 401, 'message': 'Unauthorized'}));
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: false);
      var expired = false;
      api.refresher.onExpired = () => expired = true;

      await expectLater(
        api.get<dynamic>('/employees'),
        throwsA(isA<ApiError>().having((e) => e.statusCode, 'status', 401)),
      );
      expect(expired, true);
      expect(tokens.accessToken, isNull);
      expect(await tokens.readRefreshToken(), isNull);
    });

    test('public (auth:false) 401s are not refreshed', () async {
      final tokens = MemoryTokenStore(refreshToken: 'R1');
      final adapter = FakeAdapter((o) async =>
          (401, {'statusCode': 401, 'message': 'Invalid User ID/Email or Password.'}));
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: false);

      await expectLater(
        api.post<dynamic>('/auth/login', auth: false, body: {'identifier': 'a'}),
        throwsA(isA<ApiError>().having(
            (e) => e.message, 'message', 'Invalid User ID/Email or Password.')),
      );
      expect(adapter.requests.length, 1);
    });

    test('web refresh sends X-Client and X-CSRF and no body token', () async {
      final tokens = MemoryTokenStore()..accessToken = 'old';
      final adapter = FakeAdapter((o) async {
        if (o.path == '/auth/refresh') return (200, sessionJson('new'));
        return (200, {});
      });
      final api = ApiClient.create(
          tokens: tokens, adapter: adapter, baseUrl: 'http://x/api/v1', isWeb: true);

      expect(await api.refresher.refresh(), true);
      final req = adapter.requests.single;
      expect(req.headers['X-Client'], 'web');
      expect(req.headers['X-CSRF'], '1');
      expect(req.data, <String, dynamic>{});
    });

    test('mobile with no stored refresh token does not call the server', () async {
      final adapter = FakeAdapter((o) async => (200, {}));
      final api = ApiClient.create(
          tokens: MemoryTokenStore(),
          adapter: adapter,
          baseUrl: 'http://x/api/v1',
          isWeb: false);
      expect(await api.refresher.refresh(), false);
      expect(adapter.requests, isEmpty);
    });
  });

  group('ApiError mapping', () {
    test('joins validation message arrays and keeps code', () async {
      final adapter = FakeAdapter((o) async => (400, {
            'statusCode': 400,
            'message': ['a must be longer', 'b is required'],
            'code': 'X',
          }));
      final api = ApiClient.create(
          tokens: MemoryTokenStore(), adapter: adapter, baseUrl: 'http://x/api/v1');
      try {
        await api.post<dynamic>('/y', body: {});
        fail('should throw');
      } on ApiError catch (e) {
        expect(e.message, 'a must be longer, b is required');
        expect(e.statusCode, 400);
        expect(e.code, 'X');
      }
    });

    test('transportHeaders is empty on mobile', () {
      expect(transportHeaders('/auth/login', isWeb: false), isEmpty);
      expect(transportHeaders('/auth/login', isWeb: true), {'X-Client': 'web'});
      expect(transportHeaders('/auth/logout', isWeb: true), {'X-CSRF': '1'});
    });
  });
}
