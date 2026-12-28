import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../auth/data/auth_controller.dart';
import '../../payroll/data/payroll_models.dart';

/// Read-only own profile (`GET /me/profile`, contract E14). The API answers
/// 403 to any self-edit (E15), so there is no update method.
class ProfileRepository {
  ProfileRepository(this.api);
  final ApiClient api;

  Future<Map<String, dynamic>> myProfile() async =>
      asMap(await api.get<Map<String, dynamic>>('/me/profile'));
}

final profileRepoProvider =
    Provider((ref) => ProfileRepository(ref.watch(apiClientProvider)));

final myProfileProvider = FutureProvider.autoDispose<Map<String, dynamic>>(
    (ref) => ref.watch(profileRepoProvider).myProfile());

/// `XXXXXX1234`-style masking for identifiers shown on screen.
String maskId(Object? v) {
  final s = (v ?? '').toString();
  if (s.isEmpty) return '—';
  if (s.length <= 4) return s;
  return '${'X' * (s.length - 4)}${s.substring(s.length - 4)}';
}
