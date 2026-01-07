<template>
  <oxd-modal v-if="visible" :title="$t('general.capture_face')" @close="cancel">
    <div class="face-capture-body">
      <video ref="video" autoplay playsinline></video>
      <canvas ref="canvas" style="display: none"></canvas>
      <img v-if="capturedDataUrl" :src="capturedDataUrl" class="face-preview" />

      <div
        class="face-capture-actions"
        style="
          margin-top: 12px;
          display: flex;
          gap: 8px;
          justify-content: center;
        "
      >
        <oxd-button
          v-if="!capturedDataUrl"
          type="button"
          :label="$t('CAPTURE')"
          @click="capture"
        />
        <template v-else>
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('RETAKE')"
            @click="retake"
          />
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('CONFIRM')"
            @click="confirm"
          />
        </template>
      </div>
    </div>

    <template #actions>
      <oxd-button
        type="button"
        display-type="ghost"
        :label="$t('CANCEL')"
        @click="cancel"
      />
    </template>
  </oxd-modal>
</template>

<script>
export default {
  name: 'FaceCaptureModal',
  data() {
    return {
      visible: false,
      capturedDataUrl: null,
      stream: null,
      resolver: null,
      autoUseOnCapture: false,
    };
  },
  methods: {
    async open(options = {}) {
      this.visible = true;
      this.capturedDataUrl = null;
      this.autoUseOnCapture = !!options.autoUseOnCapture;
      await this.startCamera();
      return new Promise((resolve, reject) => {
        this.resolver = {resolve, reject};
      });
    },
    async startCamera() {
      try {
        this.stream = await navigator.mediaDevices.getUserMedia({
          video: {facingMode: 'user'},
        });
        this.$refs.video.srcObject = this.stream;
      } catch (e) {
        this.$toast.error(
          this.$t('general.camera_access_error') || 'Unable to access camera',
        );
      }
    },
    stopCamera() {
      if (this.stream) {
        this.stream.getTracks().forEach((t) => t.stop());
        this.stream = null;
      }
    },
    capture() {
      const video = this.$refs.video;
      const canvas = this.$refs.canvas;
      canvas.width = video.videoWidth || 320;
      canvas.height = video.videoHeight || 240;
      const ctx = canvas.getContext('2d');
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      this.capturedDataUrl = canvas.toDataURL('image/png');
      // stop camera to freeze preview; retake will restart it
      this.stopCamera();
      this.$toast.success(this.$t('Image captured') || 'Image captured');

      // If caller requested auto-use on capture (attendance flow), resolve immediately
      if (this.autoUseOnCapture && this.resolver) {
        const base64 = this.capturedDataUrl.replace(
          /^data:image\/png;base64,/,
          '',
        );
        this.visible = false;
        this.resolver.resolve(base64);
        this.resolver = null;
        this.autoUseOnCapture = false;
      }
    },
    retake() {
      // allow the user to re-take the image
      this.capturedDataUrl = null;
      // restart camera for retake
      this.startCamera();
      this.$toast.info(
        this.$t('general.capture_again') || 'Retake your picture',
      );
    },
    confirm() {
      if (!this.capturedDataUrl) {
        this.$toast.error(
          this.$t('general.no_image_captured') || 'No image captured',
        );
        return;
      }
      const base64 = this.capturedDataUrl
        ? this.capturedDataUrl.replace(/^data:image\/png;base64,/, '')
        : null;
      this.visible = false;
      if (this.resolver) this.resolver.resolve(base64);
      this.resolver = null;
      this.$toast.success(
        this.$t('general.confirmed_image') || 'Image confirmed',
      );
    },
    cancel() {
      this.stopCamera();
      this.visible = false;
      if (this.resolver) this.resolver.reject(new Error('cancelled'));
      this.resolver = null;
    },
  },
  beforeUnmount() {
    this.stopCamera();
  },
};
</script>

<style scoped>
.face-capture-body {
  display: flex;
  flex-direction: column;
  align-items: center;
}
video {
  width: 100%;
  max-width: 480px;
  border-radius: 0.5rem;
  margin-bottom: 1rem;
}
.face-preview {
  max-width: 240px;
  border-radius: 0.5rem;
  margin-top: 0.5rem;
  border: 1px solid #ddd;
}
</style>
