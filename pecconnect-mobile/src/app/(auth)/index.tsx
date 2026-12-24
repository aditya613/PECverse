import { View, Text, StyleSheet, Pressable, ActivityIndicator, ImageBackground, KeyboardAvoidingView, Modal, Platform, TextInput } from 'react-native';
import { colors } from '@/theme/colors';
import { Image } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import Constants from 'expo-constants';
import Animated, { useSharedValue, useAnimatedStyle, withSpring } from 'react-native-reanimated';
import * as Haptics from 'expo-haptics';
import { useAuthStore } from '@/stores/useAuthStore';
import { api } from '@/utils/api';
import { useEffect, useState } from 'react';
import { Link } from 'expo-router';
import { registerAndSyncPushToken } from '@/hooks/usePushNotifications';

const isExpoGo = Constants.appOwnership === 'expo';
let GoogleSignin: any = null;
let statusCodes: any = {};

if (!isExpoGo) {
  try {
    const gSignin = require('@react-native-google-signin/google-signin');
    GoogleSignin = gSignin.GoogleSignin;
    statusCodes = gSignin.statusCodes;
    GoogleSignin.configure({
      webClientId:
        process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID ||
        '543780041775-6oh63o3lgn674sklfap5ltpaorosa7bg.apps.googleusercontent.com',
      iosClientId:
        process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID ||
        '543780041775-5ofelpimp1c25edcer4et4g23ndsou84.apps.googleusercontent.com',
    });
  } catch (e) {
    console.log('Google Sign-in native module not available:', e);
  }
}

const AnimatedPressable = Animated.createAnimatedComponent(Pressable);

export default function LoginScreen() {
  const login = useAuthStore((state) => state.login);
  const scale = useSharedValue(1);
  const [isLoggingIn, setIsLoggingIn] = useState(false);

  // Sign-in for App Store / Play Store reviewers. The server switches it on only during a review.
  const [reviewerLoginAvailable, setReviewerLoginAvailable] = useState(false);
  const [showReviewerForm, setShowReviewerForm] = useState(false);
  const [reviewerCode, setReviewerCode] = useState('');
  const [reviewerError, setReviewerError] = useState<string | null>(null);

  useEffect(() => {
    api.get('/app-version')
      .then((res) => setReviewerLoginAvailable(res.data?.reviewer_login === true))
      .catch(() => {}); // Offline or older server: keep the reviewer link hidden
  }, []);

  const handleGoogleLogin = async () => {
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light);

    if (isExpoGo) {
      // In Expo Go, the native Google Sign-In module is not linked
      if (reviewerLoginAvailable) {
        openReviewerForm();
      } else {
        alert('Google Sign-In does not work in Expo Go. Please use a development or store build.');
      }
      return;
    }

    setIsLoggingIn(true);
    try {
      await GoogleSignin.hasPlayServices();
      const signInResult = await GoogleSignin.signIn();
      const tokens = await GoogleSignin.getTokens().catch(() => ({}));

      const idToken = tokens?.idToken || signInResult?.data?.idToken || (signInResult as any)?.idToken;
      const accessToken = tokens?.accessToken || (signInResult as any)?.accessToken;
      const authToken = idToken || accessToken;

      if (authToken) {
        await handleBackendAuth(authToken, idToken, accessToken);
      } else {
        throw new Error('No authentication token received from Google.');
      }
    } catch (error: any) {
      if (error.code === statusCodes.SIGN_IN_CANCELLED) {
        console.log('User cancelled login');
      } else {
        console.error('Google Sign-in Error:', error);
        alert(error?.message || 'Google Sign-in failed. Please try again.');
      }
    } finally {
      setIsLoggingIn(false);
    }
  };

  const handleBackendAuth = async (authToken: string, idToken?: string, accessToken?: string) => {
    try {
      // Send the Google tokens to our Laravel Backend
      const res = await api.post('/auth/google', { 
        token: authToken,
        id_token: idToken,
        access_token: accessToken,
      });

      const { token, user } = res.data;

      // Save Sanctum token and user in Zustand
      await login(token, user);

      // Immediately prompt & sync push token
      registerAndSyncPushToken().catch(() => {});

      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success);
    } catch (error: any) {
      console.error('Login Failed', error.response?.data || error.message);
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Error);
      alert(error.response?.data?.message || 'Login failed. Please use your @pec.edu.in email.');

      // Sign out of Google SDK so the user can select another account if needed
      try {
        await GoogleSignin.signOut();
      } catch (e) {
        console.error('Failed to sign out of Google SDK', e);
      }
    }
  };

  const openReviewerForm = () => {
    setReviewerCode('');
    setReviewerError(null);
    setShowReviewerForm(true);
  };

  const handleReviewerLogin = async () => {
    const code = reviewerCode.trim();
    if (!code || isLoggingIn) return;

    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium);
    setReviewerError(null);
    setIsLoggingIn(true);
    try {
      const res = await api.post('/auth/guest', { code });
      const { token, user } = res.data;
      setShowReviewerForm(false);
      await login(token, user);
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success);
    } catch (error: any) {
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Error);
      const status = error.response?.status;
      if (status === 403) {
        setReviewerError('That code is not correct. Please check it and try again.');
      } else if (status === 429) {
        setReviewerError('Too many attempts. Please wait and try again.');
      } else if (status === 404) {
        setReviewerError('Reviewer sign-in is currently turned off.');
      } else {
        setReviewerError('Could not sign in. Please check your connection and try again.');
      }
    } finally {
      setIsLoggingIn(false);
    }
  };

  const animatedButtonStyle = useAnimatedStyle(() => ({
    transform: [{ scale: scale.value }],
  }));

  const onPressIn = () => {
    scale.value = withSpring(0.96, { damping: 10, stiffness: 300 });
  };

  const onPressOut = () => {
    scale.value = withSpring(1, { damping: 10, stiffness: 300 });
  };

  return (
    <ImageBackground
      source={require('../../../assets/images/mesh-bg.jpg')}
      style={styles.backgroundImage}
      resizeMode="cover"
    >
      <View style={styles.darkOverlay} />

      <View style={styles.container}>
        {/* Top Spacer */}
        <View style={styles.spacer} />

        {/* Brand & Crest Section */}
        <View style={styles.brandContainer}>
          <Image
            source={require('../../../assets/images/icon.png')}
            style={styles.crestLogo}
            resizeMode="contain"
          />
          <Text style={styles.title}>PECverse</Text>
          <Text style={styles.subtitle}>Punjab Engineering College, Chandigarh</Text>
        </View>

        {/* Unified Login Portal Box */}
        <View style={styles.portalContainer}>
          {/* Action Section */}
          <View style={styles.actionContainer}>
            <AnimatedPressable
              style={[styles.googleButton, animatedButtonStyle]}
              onPress={handleGoogleLogin}
              onPressIn={onPressIn}
              onPressOut={onPressOut}
              disabled={isLoggingIn}
            >
              {isLoggingIn ? (
                <ActivityIndicator color={colors.accent} />
              ) : (
                <>
                  <Ionicons name="lock-closed" size={20} color={colors.accent} style={styles.googleIcon} />
                  <Text style={styles.buttonText}>Sign In with PEC Email</Text>
                </>
              )}
            </AnimatedPressable>

            <Text style={styles.footerText}>
              Secured for official @pec.edu.in student accounts
            </Text>

            {reviewerLoginAvailable && (
              <Pressable onPress={openReviewerForm} disabled={isLoggingIn} hitSlop={12} accessibilityRole="button">
                <Text style={styles.reviewerLink}>App store reviewer sign-in</Text>
              </Pressable>
            )}
          </View>
        </View>
      </View>

      <Modal
        visible={showReviewerForm}
        transparent
        animationType="fade"
        onRequestClose={() => setShowReviewerForm(false)}
      >
        <KeyboardAvoidingView
          behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
          style={styles.modalBackdrop}
        >
          <View style={styles.modalCard}>
            <Text style={styles.modalTitle}>Reviewer sign-in</Text>
            <Text style={styles.modalText}>Enter the access code from the app review notes.</Text>
            <TextInput
              style={styles.codeInput}
              value={reviewerCode}
              onChangeText={setReviewerCode}
              onSubmitEditing={handleReviewerLogin}
              placeholder="Access code"
              placeholderTextColor="#71717A"
              accessibilityLabel="Access code"
              autoCapitalize="none"
              autoCorrect={false}
              autoFocus
              returnKeyType="go"
            />
            {reviewerError && <Text style={styles.errorText}>{reviewerError}</Text>}
            <View style={styles.modalActions}>
              <Pressable
                style={styles.modalButton}
                onPress={() => setShowReviewerForm(false)}
                disabled={isLoggingIn}
                accessibilityRole="button"
              >
                <Text style={styles.cancelText}>Cancel</Text>
              </Pressable>
              <Pressable
                style={[styles.modalButton, styles.submitButton, (!reviewerCode.trim() || isLoggingIn) && styles.buttonDisabled]}
                onPress={handleReviewerLogin}
                disabled={!reviewerCode.trim() || isLoggingIn}
                accessibilityRole="button"
              >
                {isLoggingIn ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.submitText}>Sign in</Text>}
              </Pressable>
            </View>
          </View>
        </KeyboardAvoidingView>
      </Modal>
    </ImageBackground>
  );
}

const styles = StyleSheet.create({
  backgroundImage: {
    flex: 1,
    width: '100%',
    height: '100%',
  },
  darkOverlay: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
    bottom: 0,
    backgroundColor: 'rgba(9, 9, 11, 0.88)',
  },
  container: {
    flex: 1,
    justifyContent: 'space-between',
    paddingHorizontal: 24,
    paddingTop: 60,
    paddingBottom: 48,
  },
  spacer: {
    height: 10,
  },
  brandContainer: {
    alignItems: 'center',
    marginTop: 20,
  },
  crestLogo: {
    width: 80,
    height: 80,
    marginBottom: 16,
  },
  title: {
    fontSize: 32,
    fontWeight: '800',
    color: '#FFFFFF',
    letterSpacing: -0.5,
    marginBottom: 4,
  },
  subtitle: {
    fontSize: 13,
    color: colors.secondaryLabel,
    textAlign: 'center',
  },
  portalContainer: {
    backgroundColor: '#18181B',
    borderRadius: 24,
    borderWidth: 1,
    borderColor: 'rgba(255,255,255,0.05)',
    padding: 32,
    marginVertical: 10,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 10 },
    shadowOpacity: 0.3,
    shadowRadius: 20,
    elevation: 8,
  },
  actionContainer: {
    width: '100%',
    alignItems: 'center',
    gap: 14,
  },
  googleButton: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#FFFFFF',
    paddingVertical: 14,
    paddingHorizontal: 24,
    borderRadius: 16,
    width: '100%',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 4 },
    shadowOpacity: 0.2,
    shadowRadius: 8,
    elevation: 3,
  },
  googleIcon: {
    marginRight: 10,
  },
  buttonText: {
    color: '#09090B',
    fontSize: 15,
    fontWeight: '700',
  },
  footerText: {
    fontSize: 12,
    color: colors.tertiaryLabel,
    textAlign: 'center',
  },
  reviewerLink: {
    fontSize: 13,
    color: colors.secondaryLabel,
    textDecorationLine: 'underline',
  },
  modalBackdrop: {
    flex: 1,
    justifyContent: 'center',
    padding: 24,
    backgroundColor: 'rgba(0, 0, 0, 0.7)',
  },
  modalCard: {
    backgroundColor: '#18181B',
    borderRadius: 24,
    borderWidth: 1,
    borderColor: 'rgba(255,255,255,0.08)',
    padding: 24,
    gap: 14,
  },
  modalTitle: {
    fontSize: 18,
    fontWeight: '700',
    color: '#FFFFFF',
  },
  modalText: {
    fontSize: 14,
    color: '#A1A1AA',
  },
  codeInput: {
    backgroundColor: '#27272A',
    borderRadius: 14,
    paddingHorizontal: 16,
    paddingVertical: 14,
    fontSize: 16,
    color: '#FFFFFF',
  },
  errorText: {
    fontSize: 13,
    color: '#F87171',
  },
  modalActions: {
    flexDirection: 'row',
    gap: 12,
  },
  modalButton: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    minHeight: 48,
    borderRadius: 14,
  },
  submitButton: {
    backgroundColor: '#2563EB',
  },
  buttonDisabled: {
    opacity: 0.5,
  },
  cancelText: {
    fontSize: 15,
    fontWeight: '600',
    color: '#A1A1AA',
  },
  submitText: {
    fontSize: 15,
    fontWeight: '700',
    color: '#FFFFFF',
  },
});
